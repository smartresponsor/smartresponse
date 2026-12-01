<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class StockingPersistenceWiringTest extends TestCase
{
    public function testHostAdmitsStockingThroughPostgresAndRegistersOwnerMigrations(): void
    {
        $root = dirname(__DIR__, 2);
        $doctrine = Yaml::parseFile($root.'/config/packages/doctrine.yaml')['doctrine'];
        $postgres = $doctrine['orm']['entity_managers']['postgres'];

        self::assertSame('postgres', $doctrine['orm']['default_entity_manager']);
        self::assertSame('postgres', $postgres['connection']);
        self::assertSame([
            'is_bundle' => false,
            'type' => 'attribute',
            'dir' => '%kernel.project_dir%/vendor/stocking/stock/src/Entity',
            'prefix' => 'App\Stocking\Entity',
        ], $postgres['mappings']['Stocking'] ?? null);
        foreach ($doctrine['orm']['entity_managers'] as $name => $manager) {
            if ('postgres' !== $name) {
                self::assertArrayNotHasKey('Stocking', $manager['mappings'] ?? []);
            }
        }

        $migrations = Yaml::parseFile($root.'/config/packages/doctrine_migrations.yaml');
        self::assertSame(
            '%kernel.project_dir%/vendor/stocking/stock/migrations',
            $migrations['doctrine_migrations']['migrations_paths']['App\Stocking\Migrations'] ?? null,
        );
        $package = InstalledVersions::getInstallPath('stocking/stock');
        self::assertIsString($package);
        self::assertFileExists($package.'/migrations/Version20260921180000CurrentBaseline.php');
        self::assertFileExists($package.'/migrations/Version20260930212500RepositoryRootEntity.php');
    }
}
