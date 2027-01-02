<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\TimeTrackBundle\Client\AllowAllClientScopeVisibility;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthResult;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Stub\MutableRoleUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientScopeVisibility;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use PHPUnit\Framework\TestCase;

final class ClientAuthServiceTest extends TestCase
{
    private InMemoryClientTokenRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryClientTokenRepository();
    }

    public function testLoginIssuesToken(): void
    {
        $user          = new TestUser('1', 'u@example.com');
        $authenticator = $this->createMock(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::success($user));

        $service = new ClientAuthService($authenticator, $this->repository, 3600);
        $result  = $service->login('u@example.com', 'secret', ClientType::Extension);

        self::assertIsArray($result);
        self::assertNotEmpty($result['token']);
        self::assertNotEmpty($result['expiresAt']);
    }

    /** Audit ZDB-I2: login() asks the capabilities provider (ANY_CONTEXT) before issuing a time token. */
    public function testLoginIssuesNoTokenToAPersonWhoMayNotUseTimeTracking(): void
    {
        $user          = new TestUser('1', 'u@example.com');
        $authenticator = $this->createStub(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::success($user));
        $provider          = new StubClientCapabilitiesProvider();
        $provider->allowed = ['chat'];

        $service = new ClientAuthService($authenticator, $this->repository, 3600, capabilities: new ClientCapabilitiesResolver($provider));

        self::assertNull($service->login('u@example.com', 'secret', ClientType::Desktop));
        self::assertSame([['u@example.com', 'time', '']], $provider->asked);
        self::assertFalse($service->mayGrantTime($user));
        $provider->allowed = ['time'];
        self::assertIsArray($service->login('u@example.com', 'secret', ClientType::Desktop));
    }

    /** Since 2.16.0: a password login grants only the time scopes the person may hold; none visible or a failing hook, no token. */
    public function testLoginGrantsOnlyTheVisibleScopes(): void
    {
        $user          = new TestUser('1', 'u@example.com');
        $authenticator = $this->createStub(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::success($user, null, [ClientScope::TimerRead, ClientScope::TimerWrite, ClientScope::MonitoringWrite]));
        $visibility         = new StubClientScopeVisibility();
        $visibility->hidden = ['timer:write'];
        $service            = new ClientAuthService($authenticator, $this->repository, 3600, scopeVisibility: $visibility);

        self::assertSame(['timer:read'], $service->login('u@example.com', 'secret', ClientType::Desktop)['scopes'] ?? null);
        self::assertSame([['1', ['timer:read', 'timer:write']]], $visibility->calls, 'monitoring:write is never asked: a password never grants it');

        $visibility->hidden = ['timer:read', 'timer:write'];
        self::assertNull($service->login('u@example.com', 'secret', ClientType::Desktop));
        $visibility->hidden = [];
        $visibility->fail   = true;
        self::assertNull($service->login('u@example.com', 'secret', ClientType::Desktop));

        $default = new ClientAuthService($authenticator, $this->repository, 3600, scopeVisibility: new AllowAllClientScopeVisibility());
        self::assertSame(['timer:read', 'timer:write'], $default->login('u@example.com', 'secret', ClientType::Desktop)['scopes'] ?? null);
        $none = $this->createStub(ClientAuthenticatorInterface::class);
        $none->method('authenticate')->willReturn(ClientAuthResult::success($user, null, [ClientScope::MonitoringWrite]));
        self::assertNull((new ClientAuthService($none, $this->repository, 3600, scopeVisibility: $visibility))->login('u@example.com', 'secret', ClientType::Desktop), 'since 2.18.0 (audit ZWB-6): an authenticator that grants nothing a password may give gets no token (before: an empty one)');
    }

    public function testLoginReturnsNullOnFailure(): void
    {
        $authenticator = $this->createMock(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::failure());

        $service = new ClientAuthService($authenticator, $this->repository, 3600);

        self::assertNull($service->login('u@example.com', 'bad', ClientType::Web));
    }

    public function testResolveUserFromValidToken(): void
    {
        $user  = new TestUser('1', 'u@example.com');
        $plain = 'test-token-value';
        $this->repository->save(new ClientToken(
            ClientAuthService::hashToken($plain),
            new DateTimeImmutable('+1 hour'),
            $user,
            ClientType::Desktop,
        ));

        $service = new ClientAuthService(
            $this->createMock(ClientAuthenticatorInterface::class),
            $this->repository,
            3600,
        );

        self::assertSame($user, $service->resolveUser($plain));
    }

    public function testLogoutRemovesToken(): void
    {
        $user  = new TestUser('1', 'u@example.com');
        $plain = 'logout-token';
        $this->repository->save(new ClientToken(
            ClientAuthService::hashToken($plain),
            new DateTimeImmutable('+1 hour'),
            $user,
            ClientType::Web,
        ));

        $service = new ClientAuthService(
            $this->createMock(ClientAuthenticatorInterface::class),
            $this->repository,
            3600,
        );

        $service->logout($plain);

        self::assertNull($service->resolveUser($plain));
    }

    public function testHashTokenIsDeterministic(): void
    {
        self::assertSame(
            ClientAuthService::hashToken('abc'),
            ClientAuthService::hashToken('abc'),
        );
    }

    public function testResolveUserSkipsTouchWhenRecentlyUsed(): void
    {
        $user  = new TestUser('1', 'u@example.com');
        $plain = 'recent-token';
        $token = new ClientToken(
            ClientAuthService::hashToken($plain),
            new DateTimeImmutable('+1 hour'),
            $user,
            ClientType::Web,
        );
        $token->touch();
        $this->repository->save($token);

        $service = new ClientAuthService(
            $this->createMock(ClientAuthenticatorInterface::class),
            $this->repository,
            3600,
        );

        self::assertSame($user, $service->resolveUser($plain));
    }

    public function testResolveUserReturnsNullForNonUserInterfaceOwner(): void
    {
        $plain = 'bad-user-token';
        $this->repository->save(new ClientToken(
            ClientAuthService::hashToken($plain),
            new DateTimeImmutable('+1 hour'),
            new class {
                public function getId(): string
                {
                    return 'x';
                }
            },
            ClientType::Web,
        ));

        $service = new ClientAuthService(
            $this->createMock(ClientAuthenticatorInterface::class),
            $this->repository,
            3600,
        );

        self::assertNull($service->resolveUser($plain));
    }

    public function testLoginUsesMinimumTokenTtl(): void
    {
        $user          = new TestUser('1', 'u@example.com');
        $authenticator = $this->createMock(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::success($user));

        $service = new ClientAuthService($authenticator, $this->repository, 0);
        $result  = $service->login('u@example.com', 'secret', ClientType::Web);

        self::assertIsArray($result);
    }

    public function testResolveUserReloadsUserSoSecondRequestSeesChangedRoles(): void
    {
        $user  = new MutableRoleUser('1', ['ROLE_ADMIN']);
        $plain = 'worker-token';
        $this->repository->save(new ClientToken(
            ClientAuthService::hashToken($plain),
            new DateTimeImmutable('+1 hour'),
            $user,
            ClientType::Desktop,
        ));

        $databaseRoles = ['ROLE_ADMIN'];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('contains')->willReturn(true);
        $entityManager->method('refresh')->willReturnCallback(static function (MutableRoleUser $refreshed) use (&$databaseRoles): void {
            $refreshed->roles = $databaseRoles;
        });

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $service = new ClientAuthService(
            $this->createMock(ClientAuthenticatorInterface::class),
            $this->repository,
            3600,
            $registry,
        );

        $firstRequestUser = $service->resolveUser($plain);
        self::assertInstanceOf(MutableRoleUser::class, $firstRequestUser);
        self::assertSame(['ROLE_ADMIN'], $firstRequestUser->getRoles());

        $databaseRoles = ['ROLE_USER'];

        $secondRequestUser = $service->resolveUser($plain);
        self::assertInstanceOf(MutableRoleUser::class, $secondRequestUser);
        self::assertSame(['ROLE_USER'], $secondRequestUser->getRoles());
    }
}
