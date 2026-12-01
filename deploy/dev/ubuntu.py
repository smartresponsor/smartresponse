#!/usr/bin/env python3
"""Owner-local canonical Host development lifecycle; no release or production state."""
import fcntl
import json
import os
import pwd
import secrets
import socket
import stat
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OWNER = 1000
PG = Path('/usr/lib/postgresql/16/bin')
PGPORT = 55432
HTTPPORT = 8000
PGUNIT = 'smartresponse-host-dev-postgres.service'
WEBUNIT = 'smartresponse-host-dev.service'
HOME = Path(pwd.getpwuid(OWNER).pw_dir)
STATE = HOME / '.local/state/smartresponse-host-dev'
DATA = STATE / 'postgres'
SOCK = STATE / 'socket'
CFG = STATE / 'environment.json'
BASE = {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': str(HOME),
        'USER': 'alex', 'LOGNAME': 'alex', 'LANG': 'C.UTF-8'}


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def cmd(args, *, env=None, quiet=False, timeout=120):
    return subprocess.run([str(a) for a in args], cwd=ROOT, env=env,
                          check=True, text=True, capture_output=quiet, timeout=timeout)


def private_dir(path):
    path.mkdir(mode=0o700, parents=True, exist_ok=True)
    s = path.lstat()
    require(stat.S_ISDIR(s.st_mode) and s.st_uid == OWNER
            and not s.st_mode & 0o077, 'PRIVATE_DIRECTORY_REQUIRED: ' + str(path))


def private_file(path, content):
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                           0o600), 'w') as out:
        out.write(content)
        out.flush()
        os.fsync(out.fileno())


def read_private(path):
    s = path.lstat()
    require(stat.S_ISREG(s.st_mode) and s.st_uid == OWNER
            and stat.S_IMODE(s.st_mode) == 0o600, 'PRIVATE_FILE_REQUIRED: ' + str(path))
    return path.read_text()


def active(unit):
    return subprocess.run(['systemctl', '--user', 'is-active', '--quiet', unit],
                          timeout=10).returncode == 0


def assert_unit(unit, expected):
    pid = int(cmd(['systemctl', '--user', 'show', unit, '-p', 'MainPID', '--value'],
                  quiet=True, timeout=10).stdout.strip())
    proc = Path('/proc') / str(pid)
    require(pid > 0 and proc.stat().st_uid == OWNER, 'UNEXPECTED_SERVICE_OWNER: ' + unit)
    args = proc.joinpath('cmdline').read_bytes().split(b'\0')
    require(all(os.fsencode(a) in args for a in expected), 'UNEXPECTED_SERVICE_COMMAND: ' + unit)


def free(port):
    with socket.socket() as sock:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        sock.bind(('127.0.0.1', port))


def start(unit, args):
    cmd(['systemd-run', '--user', '--collect', '--unit', unit,
         '--property=WorkingDirectory=' + str(ROOT), '--property=Type=exec',
         '--property=UMask=0077', *args], timeout=30)


def stop(unit, expected):
    if active(unit):
        assert_unit(unit, expected)
        cmd(['systemctl', '--user', 'stop', unit], timeout=45)


def env_load():
    env = json.loads(read_private(CFG))
    require(env['APP_ENV'] == 'dev' and env['APP_DEBUG'] == '1', 'DEV_ENV_REQUIRED')
    for key, db in [('DATABASE_URL', 'app_dev'), ('PLATFORM_DATA_DATABASE', 'app_dev'),
                    ('OBJECT_REVIEW_DATABASE', 'review_dev'), ('FACT_DATA_DATABASE_URL', 'app_dev')]:
        from urllib.parse import urlsplit
        parsed = urlsplit(env[key])
        require(parsed.scheme == 'postgresql' and parsed.hostname == '127.0.0.1'
                and parsed.port == PGPORT and parsed.path == '/' + db, 'DEV_DB_BINDING_REQUIRED')
    return dict(BASE, **env)


def setup():
    private_dir(STATE)
    for n in ('socket', 'sessions', 'cache', 'shared'):
        private_dir(STATE / n)
    for n in ('var', 'var/cache', 'var/log', 'var/resolving', 'var/platform_system.sqlite'):
        p = ROOT / n
        require(not p.is_symlink(), 'CANONICAL_STATE_SYMLINK: ' + n)
        if p.exists():
            require(os.access(p, os.W_OK), 'CANONICAL_STATE_NOT_WRITABLE: ' + n)
    if not CFG.exists():
        require(not DATA.exists(), 'EXISTING_CLUSTER_WITHOUT_ENV')
        password = secrets.token_hex(32)
        dsn = lambda db: f'postgresql://alex:{password}@127.0.0.1:{PGPORT}/{db}?serverVersion=16&charset=utf8'
        env = {
            'APP_ENV': 'dev', 'APP_DEBUG': '1', 'APP_SECRET': secrets.token_hex(32),
            'DATABASE_URL': dsn('app_dev'), 'PLATFORM_DATA_DATABASE': dsn('app_dev'),
            'OBJECT_REVIEW_DATABASE': dsn('review_dev'), 'FACT_DATA_DATABASE_URL': dsn('app_dev'),
            'APP_CACHE_DIR': str(STATE/'cache'), 'APP_SHARE_DIR': str(STATE/'shared'),
            'APP_DATA_DATABASE_URL': 'sqlite:///' + str(STATE/'app_data.sqlite'),
            'PLATFORM_SYSTEM_DATABASE': 'sqlite:///' + str(ROOT/'var/platform_system.sqlite'),
            'DEFAULT_URI': 'http://127.0.0.1:8000',
            'MESSENGER_TRANSPORT_DSN': 'in-memory://', 'RABBITMQ_DSN': 'in-memory://',
            'MAILER_DSN': 'null://null', 'LOCK_DSN': 'flock', 'FACT_STORE_DRIVER': 'file',
            'REDIS_URL': 'redis://127.0.0.1:1', 'REDIS_DSN': 'redis://127.0.0.1:1',
            'MESSAGING_PRESENCE_REDIS_DSN': 'redis://127.0.0.1:1',
            'ELASTICSEARCH_URL': 'http://127.0.0.1:1', 'MEILI_URL': 'http://127.0.0.1:1',
            'MESSAGING_MEILI_URL': 'http://127.0.0.1:1',
            'MERCURE_URL': 'http://127.0.0.1:1/.well-known/mercure',
            'MERCURE_PUBLISH_URL': 'http://127.0.0.1:1/.well-known/mercure',
            'MERCURE_PUBLIC_URL': 'http://127.0.0.1:1/.well-known/mercure',
            'GOOGLE_API_KEY': '', 'GOOGLE_CLIENT_ID': '', 'GOOGLE_CLIENT_SECRET': '',
            'DELIVERING_TELNYX_API_KEY': '', 'DELIVERING_APNS_PRIVATE_KEY': '',
            'DELIVERING_FCM_SERVICE_ACCOUNT_JSON': '',
        }
        private_file(CFG, json.dumps(env, indent=2) + '\n')
    env = env_load()
    if not DATA.exists():
        from urllib.parse import urlsplit
        pw = STATE / 'initdb-password'
        if pw.exists():
            require(read_private(pw).strip() == urlsplit(env['DATABASE_URL']).password,
                    'INITDB_PASSWORD_MISMATCH')
        else:
            private_file(pw, urlsplit(env['DATABASE_URL']).password + '\n')
        try:
            cmd([PG/'initdb', '-D', DATA, '-U', 'alex', '--auth-local=peer',
                 '--auth-host=scram-sha-256', '--pwfile='+str(pw), '--no-locale', '-E', 'UTF8'],
                env=BASE)
        finally:
            pw.unlink(missing_ok=True)
    private_dir(DATA)
    require((DATA/'PG_VERSION').read_text().strip() == '16', 'DEV_PG_VERSION_REQUIRED')
    return env


def sql(db, query):
    return cmd([PG/'psql', '-X', '-h', SOCK, '-p', PGPORT, '-U', 'alex', '-d', db,
                '-v', 'ON_ERROR_STOP=1', '-At', '-c', query], env=BASE, quiet=True,
               timeout=30).stdout.strip()


def console(args, env):
    cmd(['/usr/bin/php', '-d', 'variables_order=EGPCS', '-d', 'xdebug.mode=off',
         '-d', 'session.save_path='+str(STATE/'sessions'), 'bin/console', *args], env=env,
        timeout=180)


def up():
    require(not active(WEBUNIT) or active(PGUNIT), 'DEV_WEB_WITHOUT_DB')
    if active(WEBUNIT):
        assert_unit(WEBUNIT, ['127.0.0.1:8000', 'public/router.php'])
    else:
        free(HTTPPORT)  # Never terminate an unrelated process.
    if not active(PGUNIT):
        free(PGPORT)
    env = setup()
    if not active(PGUNIT):
        start(PGUNIT, [PG/'postgres', '-D', DATA, '-h', '127.0.0.1',
                       '-p', str(PGPORT), '-k', SOCK])
    for _ in range(100):
        r = subprocess.run([str(PG/'pg_isready'), '-h', str(SOCK), '-p', str(PGPORT)],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=3)
        if r.returncode == 0:
            break
        time.sleep(.1)
    else:
        raise RuntimeError('DEV_POSTGRES_NOT_READY')
    assert_unit(PGUNIT, ['-D', str(DATA)])
    require(sql('postgres', 'SHOW data_directory') == str(DATA), 'DEV_CLUSTER_IDENTITY_MISMATCH')
    for db in ('app_dev', 'review_dev'):
        if sql('postgres', "SELECT count(*) FROM pg_database WHERE datname='"+db+"'") == '0':
            cmd([PG/'createdb', '-h', SOCK, '-p', PGPORT, '-U', 'alex', db], env=BASE)
        require(sql('postgres', "SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname='"+db+"'") == 'alex',
                'DEV_DB_OWNER_MISMATCH')
        sql(db, 'CREATE EXTENSION IF NOT EXISTS ltree')
    marker = STATE/'app-schema-created'
    if not marker.exists():
        require(sql('app_dev', "SELECT count(*) FROM pg_tables WHERE schemaname='public'") == '0',
                'EXISTING_DEV_SCHEMA_REQUIRES_EXPLICIT_ADOPTION')
        console(['doctrine:schema:create', '--em=postgres', '--env=dev', '--no-interaction'], env)
        private_file(marker, 'app_dev\n')
    else:
        require(read_private(marker) == 'app_dev\n', 'DEV_SCHEMA_MARKER_INVALID')
    nav = STATE/'navigation-bootstrap'
    if not nav.exists():
        console(['navigation:database:import-config', '--env=dev', '--no-interaction'], env)
        private_file(nav, 'imported\n')
    if not active(WEBUNIT):
        start(WEBUNIT, ['/usr/bin/python3', '-I', '-B', str(Path(__file__).resolve()), 'serve'])
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1', HTTPPORT), timeout=.2):
                break
        except OSError:
            time.sleep(.1)
    else:
        raise RuntimeError('DEV_HTTP_NOT_READY')
    assert_unit(WEBUNIT, ['127.0.0.1:8000', 'public/router.php'])
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    for path, expected in [('/', 200), ('/api/message', 401)]:
        req = urllib.request.Request('http://127.0.0.1:8000'+path,
                                     headers={'Accept': 'text/html' if path=='/' else 'application/json'})
        try:
            response = opener.open(req, timeout=45)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            print('CANONICAL_DEV_HTTP', path, response.status, flush=True)
            require(response.status == expected, 'DEV_HTTP_SMOKE_FAILED: '+path)
    print('CANONICAL_OWNER_DEV_RUNTIME_ACTIVE', flush=True)


def main():
    require(os.getuid() == OWNER and os.geteuid() == OWNER, 'OWNER_UID_REQUIRED')
    require(ROOT == HOME/'smartresponse/App', 'CANONICAL_APP_REQUIRED')
    action = sys.argv[1] if len(sys.argv)>1 else 'status'
    if action == 'serve':
        env = env_load()
        os.chdir(ROOT)
        os.execve('/usr/bin/php', ['php', '-d', 'variables_order=EGPCS', '-d', 'xdebug.mode=off',
                 '-d', 'session.save_path='+str(STATE/'sessions'), '-S', '127.0.0.1:8000',
                 '-t', 'public', 'public/router.php'], env)
    if action == 'console':
        console(sys.argv[2:], env_load())
        return
    require(action in ('up', 'down', 'status'), 'USE_UP_DOWN_STATUS_OR_CONSOLE')
    private_dir(STATE)
    with os.fdopen(os.open(STATE/'lifecycle.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600), 'r+') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if action == 'up':
            up()
        elif action == 'down':
            stop(WEBUNIT, ['127.0.0.1:8000', 'public/router.php'])
            stop(PGUNIT, ['-D', str(DATA)])
            print('CANONICAL_DEV_STOPPED_DATA_RETAINED')
        else:
            print('DEV_POSTGRES', active(PGUNIT), 'DEV_HTTP', active(WEBUNIT))


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, OSError, subprocess.CalledProcessError, subprocess.TimeoutExpired) as error:
        print('DEV_LIFECYCLE_STOP', type(error).__name__,
              str(error) if isinstance(error, RuntimeError) else 'inspect local service logs', file=sys.stderr)
        sys.exit(1)
