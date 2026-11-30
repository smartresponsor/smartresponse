<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Accessing\Entity\Access\AccessEntity;
use App\Service\Messaging\MessagingAuthenticatedObjectService;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Uuid;

final class MessagingAuthenticatedObjectServiceTest extends TestCase
{
    private TokenStorage $storage;
    private MessagingAuthenticatedObjectService $service;

    protected function setUp(): void
    {
        $this->storage = new TokenStorage();
        $container = new Container();
        $container->set('security.token_storage', $this->storage);
        $container->set('security.authorization_checker', new AuthorizationChecker(
            $this->storage,
            new AccessDecisionManager([new AuthenticatedVoter(new AuthenticationTrustResolver())]),
        ));
        $this->service = new MessagingAuthenticatedObjectService(new Security($container));
    }

    public function testNoTokenOrUnrelatedPrincipalDoesNotResolve(): void
    {
        self::assertNull($this->service->resolve());
        $this->storage->setToken(new UsernamePasswordToken(new InMemoryUser('unrelated', null), 'main'));
        self::assertNull($this->service->resolve());
    }

    public function testUnpersistedAccessAccountDoesNotResolve(): void
    {
        $user = new AccessEntity('synthetic@example.invalid');
        $this->storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        self::assertNull($this->service->resolve());
    }

    public function testCanonicalObjectIdentityConversionAndTokenReplacement(): void
    {
        $first = $this->account(123, 'first@example.invalid');
        $second = $this->account(456, 'second@example.invalid');

        $this->storage->setToken(new UsernamePasswordToken($first, 'main', $first->getRoles()));
        $uuid = $this->service->resolve();
        self::assertNotNull($uuid);
        self::assertSame($first->getObjectUuid(), Uuid::fromString($uuid)->toBase32());
        self::assertSame($uuid, $this->service->resolve());
        self::assertNotSame((string) $first->getId(), $uuid);
        self::assertNotSame($first->getUserIdentifier(), $uuid);

        $this->storage->setToken(new UsernamePasswordToken($second, 'main', $second->getRoles()));
        $replacement = $this->service->resolve();
        self::assertNotNull($replacement);
        self::assertSame($second->getObjectUuid(), Uuid::fromString($replacement)->toBase32());
        self::assertNotSame($uuid, $replacement);

        $this->storage->setToken(null);
        self::assertNull($this->service->resolve());
    }

    public function testRememberedAndImpersonatedAccountsDoNotResolve(): void
    {
        $user = $this->account(123, 'first@example.invalid');
        $other = $this->account(456, 'second@example.invalid');

        $this->storage->setToken(new RememberMeToken($user, 'main'));
        self::assertNull($this->service->resolve());
        $this->storage->setToken(new SwitchUserToken(
            $other,
            'main',
            $other->getRoles(),
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
        ));
        self::assertNull($this->service->resolve());
    }

    private function account(int $id, string $email): AccessEntity
    {
        $account = new AccessEntity($email);
        // Simulate a hydrated identifier; database persistence is a separate gate.
        (new \ReflectionProperty(AccessEntity::class, 'id'))->setValue($account, $id);

        return $account;
    }
}
