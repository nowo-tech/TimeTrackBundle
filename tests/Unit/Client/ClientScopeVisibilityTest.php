<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use ArrayObject;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\TimeTrackBundle\Client\AllowAllClientScopeVisibility;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthResult;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Dto\DeviceCodeGrant;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Port\ClientCredentialMinterGate;
use Nowo\TimeTrackBundle\Port\Internal\TaskProviderInterface;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Stub\RevokingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientScopeVisibility;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\ClientApiStack;
use Nowo\TimeTrackBundle\Tests\Support\SwitchableUserChecker;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use stdClass;
use Stringable;
use Throwable;
use TypeError;

use function array_map;
use function in_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.16.0 (Beacon 2026-12-23): the host's {@see ClientScopeVisibilityInterface} decides which requested scopes the
 * approval shows and grants; a hidden scope is never granted, a failing hook hides everything (fail closed).
 */
final class ClientScopeVisibilityTest extends TestCase
{
    private ClientApiStack $stack;

    /** @var ArrayObject<int, ClientApiEvent> */
    private ArrayObject $events;

    private StubClientScopeVisibility $visibility;

    private TestUser $user;

    /** @var ArrayObject<int, array{0: mixed, 1: string, 2: array<mixed>}> */
    private ArrayObject $logs;

    protected function setUp(): void
    {
        $this->stack = new ClientApiStack($this->createStub(ClientAuthenticatorInterface::class), $this->createStub(TaskProviderInterface::class));
        /** @var ArrayObject<int, ClientApiEvent> $events */
        $events       = new ArrayObject();
        $this->events = $events;
        $this->stack->dispatcher->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event) use ($events): void {
            $events[] = $event;
        });
        $this->visibility = new StubClientScopeVisibility();
        $this->user       = new TestUser('u-1', 'u@example.com');
        /** @var ArrayObject<int, array{0: mixed, 1: string, 2: array<mixed>}> $logs */
        $logs       = new ArrayObject();
        $this->logs = $logs;
    }

    public function testTheDefaultShowsAndGrantsEveryScope(): void
    {
        foreach ([null, new AllowAllClientScopeVisibility()] as $visibility) {
            $service           = $this->service($visibility, false);
            [$grant, $pending] = $this->pending($service, [$this->chat()]);
            self::assertSame(['chat:read', 'chat:support'], $service->visibleScopesOf($this->user, $this->chat()));
            self::assertSame([['chat', ['chat:read', 'chat:support']]], $this->families($service->approvableFamilies($pending, $this->user)));
            $service->approve($pending, $this->user, null, ['chat']);
            self::assertSame(['chat:read', 'chat:support'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);
        }
        self::assertSame(['a', 'b'], (new AllowAllClientScopeVisibility())->visibleScopes('u-1', ['a', 'b']));
    }

    public function testAHiddenScopeIsNeitherShownNorGranted(): void
    {
        $this->visibility->hidden = ['chat:support'];
        $this->visibility->extra  = ['chat:admin', 'timer:write'];
        $service                  = $this->service();
        [$grant, $pending]        = $this->pending($service, [$this->chat()]);

        self::assertSame([['chat', ['chat:read']]], $this->families($service->approvableFamilies($pending, $this->user)), 'values the request does not ask for are ignored');
        self::assertSame(['u-1', ['chat:read', 'chat:support']], $this->visibility->calls[0]);

        $service->approve($pending, $this->user, null, ['chat']);
        self::assertSame(['chat:read'], $pending->getScopeValues(), 'the request keeps the granted scopes only');
        self::assertSame(['chat:read'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);
        self::assertSame(['device_approved:chat:'], $this->audit());
    }

    public function testAFamilyWithNoVisibleScopeIsRefusedUnderTheLock(): void
    {
        $service           = $this->service();
        [$grant, $pending] = $this->pending($service, [$this->chat()]);
        // The page showed the scope; the person lost it before Approve.
        self::assertCount(1, $service->approvableFamilies($pending, $this->user));
        $this->visibility->hidden = ['chat:read', 'chat:support'];
        self::assertSame([], $service->approvableFamilies($pending, $this->user));

        try {
            $service->approve($pending, $this->user, null, ['chat']);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED, $refused->reason);
        }
        self::assertSame(DeviceAuthorizationStatus::Denied, $pending->getStatus());
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error);
        self::assertSame(['device_denied:chat:scope_family_not_granted'], $this->audit());
    }

    public function testInAMultiFamilyRequestOnlyTheHiddenFamilyIsLeftOut(): void
    {
        $this->visibility->hidden = ['chat:read', 'chat:support'];
        $service                  = $this->service();
        [$grant, $pending]        = $this->pending($service, [$this->time(), $this->chat()]);
        self::assertSame([['time', ['timer:read']]], $this->families($service->approvableFamilies($pending, $this->user)));

        // A forged form ticks the hidden family too.
        $service->approve($pending, $this->user, null, ['time', 'chat']);
        self::assertSame(DeviceAuthorization::FAMILY_APPROVED, $pending->getFamilyState('time'));
        self::assertSame(DeviceAuthorization::FAMILY_DENIED, $pending->getFamilyState('chat'));
        self::assertSame(['device_denied:chat:scope_family_not_granted', 'device_approved:time:'], $this->audit());
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error);

        $this->visibility->hidden = ['chat:support'];
        [$grant, $pending]        = $this->pending($service, [$this->time(), $this->chat()]);
        $service->approve($pending, $this->user, null, ['time', 'chat']);
        self::assertSame(['chat:read'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);
        self::assertSame(['timer:read'], $service->poll($grant->deviceCode, null, 'time')->token['scopes'] ?? null);
    }

    public function testAFailingHookHidesEverythingAndLogsNeutrally(): void
    {
        $this->visibility->fail = true;
        $service                = $this->service();
        [$grant, $pending]      = $this->pending($service, [$this->time(), $this->chat()]);
        self::assertSame([], $service->approvableFamilies($pending, $this->user));

        try {
            $service->approve($pending, $this->user, null, ['time', 'chat']);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED, $refused->reason);
        }
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'time')->error);
        self::assertNotEmpty($this->logs);
        foreach ($this->logs as [$level, $message, $context]) {
            self::assertSame('warning', $level);
            self::assertSame('TimeTrack hid the requested scopes: the scope visibility check failed.', $message);
            self::assertSame('scope_visibility_failed', $context['action'] ?? null);
            self::assertStringNotContainsString('u-1', $message . json_encode($context, JSON_THROW_ON_ERROR), 'neither the user nor the exception message');
        }
    }

    public function testAUserWithoutAnIdSeesNothing(): void
    {
        self::assertSame([], $this->service()->visibleScopesOf(new stdClass(), $this->chat()));
        self::assertSame([], $this->visibility->calls, 'not asked');
    }

    public function testNarrowingNeverAddsAScope(): void
    {
        $single = new DeviceAuthorization('d', 'u', ClientType::Desktop, 'x', ['timer:read', 'timer:write'], new DateTimeImmutable('+1 hour'), new DateTimeImmutable());
        $single->narrowScopes('time', ['timer:write', 'monitoring:write']);
        self::assertSame(['timer:write'], $single->getScopeValues());
        $single->narrowScopes('chat', []);
        self::assertSame(['timer:write'], $single->getScopeValues(), 'another family leaves it alone');

        $multi = new DeviceAuthorization('d2', 'u2', ClientType::Desktop, 'x', ['timer:read'], new DateTimeImmutable('+1 hour'), new DateTimeImmutable());
        $multi->offerFamilies([$this->time(), $this->chat()]);
        $multi->narrowScopes('chat', ['chat:support', 'chat:admin']);
        self::assertSame([['time', ['timer:read']], ['chat', ['chat:support']]], $this->families($multi->getOfferedFamilies()));
        $multi->narrowScopes('time', []);
        self::assertSame([], $multi->getScopeValues());
        self::assertSame([['time', []], ['chat', ['chat:support']]], $this->families($multi->getOfferedFamilies()));
    }

    /** Since 2.18.0 (Beacon #797): an identity grant replaces the time scopes of a single or a multi-family request. */
    public function testNarrowToIdentityReplacesTheTimeScopesOnly(): void
    {
        $single = new DeviceAuthorization('d', 'u', ClientType::Desktop, 'x', ['timer:read', 'timer:write'], new DateTimeImmutable('+1 hour'), new DateTimeImmutable());
        $single->narrowToIdentity('chat', 'identity:read');
        self::assertSame(['timer:read', 'timer:write'], $single->getScopeValues(), 'another family leaves it alone');
        $single->narrowToIdentity('time', 'identity:read');
        self::assertSame(['identity:read'], $single->getScopeValues());

        $multi = new DeviceAuthorization('d2', 'u2', ClientType::Desktop, 'x', ['timer:read'], new DateTimeImmutable('+1 hour'), new DateTimeImmutable());
        $multi->offerFamilies([$this->time(), $this->chat()]);
        $multi->narrowToIdentity('time', 'identity:read');
        self::assertSame(['identity:read'], $multi->getScopeValues());
        self::assertSame([['time', ['identity:read']], ['chat', ['chat:read', 'chat:support']]], $this->families($multi->getOfferedFamilies()));
    }

    /** Since 2.18.0 (Beacon #797): a password login never issues a token holding `identity:read` alone, nor an empty one. */
    public function testAPasswordLoginNeverIssuesAnIdentityToken(): void
    {
        $auth = $this->stack->authService;
        self::assertNull($auth->passwordScopes($this->user, ClientAuthResult::success($this->user, null, ['identity:read'])));
        self::assertNull($auth->passwordScopes($this->user, ClientAuthResult::success($this->user, null, ['monitoring:write'])), 'audit ZWB-6: no empty token either');
        $mixed = $auth->passwordScopes($this->user, ClientAuthResult::success($this->user, null, ['identity:read', 'timer:read']));
        self::assertIsArray($mixed);
        self::assertContains(ClientScope::TimerRead, $mixed);
        self::assertNotContains(ClientScope::IdentityRead, $mixed);
    }

    /** Audit ZPK-1: a database failure of the hook reaches the transaction runner; nothing is logged as "hidden". */
    public function testADatabaseFailureIsRethrownNotHidden(): void
    {
        $deadlock = new DeadlockException(new class('Deadlock found') extends AbstractException {
        }, null);
        foreach ([$deadlock, new TransientStorageFailure()] as $failure) {
            $hook = new class($failure) implements ClientScopeVisibilityInterface {
                public function __construct(private readonly Throwable $failure)
                {
                }

                public function visibleScopes(string $userId, array $requestedScopes): array
                {
                    throw $this->failure;
                }
            };
            try {
                $this->service($hook)->visibleScopesOf($this->user, $this->chat());
                self::fail('rethrown');
            } catch (Throwable $thrown) {
                self::assertSame($failure, $thrown);
            }
        }
        self::assertCount(0, $this->logs);

        // Under approve()'s unit too: the request stays pending (nothing decided, nothing saved).
        $service           = $this->service($hook);
        [$grant, $pending] = $this->pending($service, [$this->chat()]);
        $thrown            = null;
        try {
            $service->approve($pending, $this->user, null, ['chat']);
        } catch (Throwable $thrown) {
        }
        self::assertInstanceOf(TransientStorageFailure::class, $thrown);
        self::assertSame(DeviceAuthorizationStatus::Pending, $pending->getStatus());
        self::assertSame('authorization_pending', $service->poll($grant->deviceCode, null, 'chat')->error);
    }

    /** ZPK-6: a hook that breaks its return type is a failing hook (fail closed). */
    public function testAWrongReturnTypeIsFailClosed(): void
    {
        $hook = new class implements ClientScopeVisibilityInterface {
            public mixed $answer = 'chat:read';

            public function visibleScopes(string $userId, array $requestedScopes): array
            {
                /* @phpstan-ignore return.type */
                return $this->answer;
            }
        };
        self::assertSame([], $this->service($hook)->visibleScopesOf($this->user, $this->chat()));
        self::assertSame('scope_visibility_failed', $this->logs[0][2]['action'] ?? null);
        self::assertSame(TypeError::class, $this->logs[0][2]['exception'] ?? null);

        $hook->answer = ['chat:support', 42, null, 'chat:support', ['chat:read']];
        self::assertSame(['chat:support'], $this->service($hook)->visibleScopesOf($this->user, $this->chat()), 'only requested strings, once');
    }

    /** Audit ZPK-2: approve() grants only the scopes the page showed that are still visible. */
    public function testApproveGrantsOnlyScopesShownAndStillVisible(): void
    {
        $this->visibility->hidden = ['chat:support'];
        $service                  = $this->service();
        [$grant, $pending]        = $this->pending($service, [$this->chat()]);
        $shown                    = ['chat' => $service->approvableFamilies($pending, $this->user)[0]->scopes];
        self::assertSame(['chat' => ['chat:read']], $shown);

        $this->visibility->hidden = []; // the host allows chat:support after the page was shown
        $service->approve($pending, $this->user, null, ['chat'], [], null, $shown);
        self::assertSame(['chat:read'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);

        // A family the page did not show at all is not granted.
        [, $other] = $this->pending($service, [$this->time(), $this->chat()]);
        $service->approve($other, $this->user, null, ['time', 'chat'], [], null, ['time' => ['timer:read']]);
        self::assertSame(DeviceAuthorization::FAMILY_DENIED, $other->getFamilyState('chat'));
        self::assertSame(['device_denied:chat:scope_family_not_granted', 'device_approved:time:'], $this->audit());
    }

    /** Audit ZPK-3: a role lost between Approve and the device's fetch narrows the token, or refuses it. */
    public function testTheFetchAsksAgain(): void
    {
        $service           = $this->service();
        [$grant, $pending] = $this->pending($service, [$this->chat()]);
        $service->approve($pending, $this->user, null, ['chat']);
        $this->visibility->hidden = ['chat:support'];
        self::assertSame(['chat:read'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);

        $this->visibility->hidden = [];
        [$grant, $pending]        = $this->pending($service, [$this->time(), $this->chat()]);
        $service->approve($pending, $this->user, null, ['time', 'chat']);
        $this->visibility->hidden = ['chat:support'];
        self::assertSame(['chat:read'], $service->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);
        $this->visibility->fail = true;
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'time')->error);
        self::assertContains('device_denied:time:scope_family_not_granted', $this->audit());

        $this->visibility->fail = false;
        [$grant, $pending]      = $this->pending($service, [$this->chat()]);
        $service->approve($pending, $this->user, null, ['chat']);
        $this->visibility->hidden = ['chat:read', 'chat:support'];
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error);
        self::assertContains('device_denied:chat:scope_family_not_granted', $this->audit());
    }

    private function service(?ClientScopeVisibilityInterface $visibility = null, bool $useStub = true): DeviceAuthorizationService
    {
        $families              = $this->registry();
        $capabilities          = new StubClientCapabilitiesProvider();
        $capabilities->allowed = ['time', 'chat'];
        $logs                  = $this->logs;

        return new DeviceAuthorizationService(
            $this->stack->devices,
            new ClientCredentialMinterGate(new RevokingFamilyCredentialMinter()),
            $this->stack->authService,
            $this->stack->auditor,
            $this->stack->rateLimiter,
            clock: $this->stack->clock,
            accountChecker: new ClientAccountChecker(new SwitchableUserChecker(), $this->stack->tokens, false),
            families: $families,
            logger: new class($logs) extends AbstractLogger {
                /** @param ArrayObject<int, array{0: mixed, 1: string, 2: array<mixed>}> $logs */
                public function __construct(private readonly ArrayObject $logs)
                {
                }

                /** @param array<mixed> $context */
                public function log(mixed $level, string|Stringable $message, array $context = []): void
                {
                    $this->logs[] = [$level, (string) $message, $context];
                }
            },
            capabilities: new ClientCapabilitiesResolver($capabilities, $families),
            scopeVisibility: $useStub ? ($visibility ?? $this->visibility) : $visibility,
        );
    }

    /**
     * @param non-empty-list<DeviceScopeRequest> $families
     *
     * @return array{0: DeviceCodeGrant, 1: DeviceAuthorization}
     */
    private function pending(DeviceAuthorizationService $service, array $families): array
    {
        $this->events->exchangeArray([]);
        $grant   = $service->startFamilies(ClientType::Desktop, 'Laptop', $families);
        $pending = $service->findPending($grant->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $pending);

        return [$grant, $pending];
    }

    /**
     * @param list<DeviceScopeRequest> $families
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function families(array $families): array
    {
        return array_map(static fn (DeviceScopeRequest $family): array => [$family->family, $family->scopes], $families);
    }

    private function registry(): DeviceScopeFamilyRegistry
    {
        return new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider([
            'chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read', 'chat:support' => 'Answer support tickets']],
        ])]);
    }

    private function time(): DeviceScopeRequest
    {
        return new DeviceScopeRequest('time', ['timer:read']);
    }

    private function chat(): DeviceScopeRequest
    {
        return new DeviceScopeRequest('chat', ['chat:read', 'chat:support']);
    }

    /**
     * @return list<string>
     */
    private function audit(): array
    {
        $lines = [];
        foreach ($this->events as $event) {
            if (in_array($event->action, [ClientApiAuditAction::DeviceApproved, ClientApiAuditAction::DeviceDenied], true)) {
                $lines[] = $event->action->value . ':' . $event->scopeFamily . ':' . $event->reason;
            }
        }

        return $lines;
    }
}
