<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use ArrayObject;
use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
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
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\ClientApiStack;
use Nowo\TimeTrackBundle\Tests\Support\SwitchableUserChecker;
use PHPUnit\Framework\TestCase;
use stdClass;

use function array_filter;
use function array_map;
use function array_values;
use function in_array;
use function str_starts_with;

/**
 * Since 2.7.0 (Q-BD-6 option B): the service side of a multi-family request on a store without row locks (the unlocked
 * fallback hosts' own stores get): approval by ticked families, refusals, per-family exchange.
 */
final class DeviceFamiliesServiceTest extends TestCase
{
    private ClientApiStack $stack;

    /** @var ArrayObject<int, ClientApiEvent> */
    private ArrayObject $events;

    private RevokingFamilyCredentialMinter $minter;

    private StubClientCapabilitiesProvider $capabilities;

    private SwitchableUserChecker $checker;

    private TestUser $user;

    protected function setUp(): void
    {
        $this->stack = new ClientApiStack($this->createStub(ClientAuthenticatorInterface::class), $this->createStub(TaskProviderInterface::class));
        /** @var ArrayObject<int, ClientApiEvent> $events */
        $events       = new ArrayObject();
        $this->events = $events;
        $this->stack->dispatcher->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event) use ($events): void {
            $events[] = $event;
        });
        $this->minter                = new RevokingFamilyCredentialMinter();
        $this->capabilities          = new StubClientCapabilitiesProvider();
        $this->capabilities->allowed = ['time', 'chat', 'tasks'];
        $this->checker               = new SwitchableUserChecker();
        $this->user                  = new TestUser('u-1', 'u@example.com');
    }

    public function testTheHostPageWithoutFamiliesApprovesTheFirstFamilyOnly(): void
    {
        $service = $this->service();
        $pending = $this->pending($service, [$this->time(), $this->chat()]);

        self::assertSame('cred-1', $service->approve($pending, $this->user));
        self::assertSame(DeviceAuthorization::FAMILY_APPROVED, $pending->getFamilyState('time'));
        self::assertSame(DeviceAuthorization::FAMILY_DENIED, $pending->getFamilyState('chat'));
        self::assertSame('cred-1', $pending->getCredentialId());
        self::assertSame(['device_denied:chat:scope_family_not_selected', 'device_approved:time:'], $this->audit());
    }

    public function testNothingTickedOrNothingGrantableDeniesTheRequest(): void
    {
        $service = $this->service();
        $pending = $this->pending($service, [$this->time(), $this->chat()]);
        try {
            $service->approve($pending, $this->user, null, []);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::NOTHING_SELECTED, $refused->reason);
        }
        self::assertSame(DeviceAuthorizationStatus::Denied, $pending->getStatus());
        self::assertSame(['device_denied:time:scope_family_not_selected', 'device_denied:chat:scope_family_not_selected'], $this->audit(), 'one event per offered family');

        $this->capabilities->allowed = ['tasks'];
        $other                       = $this->pending($service, [$this->time(), $this->chat()]);
        try {
            $service->approve($other, $this->user, null, ['time', 'chat']);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED, $refused->reason);
        }
        self::assertSame([], $this->minter->revoked);
        self::assertSame([], $service->approvableFamilies($other, $this->user));
    }

    public function testAnUnregisteredFamilyIsDroppedAtApproval(): void
    {
        $service = $this->service();
        $pending = $this->pending($service, [$this->time(), new DeviceScopeRequest('voice', ['voice:call'])]);
        self::assertTrue($service->isFamilyAvailable($pending));
        self::assertSame(['time'], array_map(static fn (DeviceScopeRequest $r): string => $r->family, $service->approvableFamilies($pending, $this->user)));

        $service->approve($pending, $this->user, null, ['time', 'voice']);
        self::assertSame(DeviceAuthorization::FAMILY_DENIED, $pending->getFamilyState('voice'));
        self::assertContains('device_denied:voice:scope_family_unavailable', $this->audit());
    }

    public function testEachFamilyExchangesOnceAndRefusalsAreForThatFamilyOnly(): void
    {
        $service = $this->service();
        $grant   = $service->startFamilies(ClientType::Desktop, 'Laptop', [$this->time(), $this->chat(), $this->tasks()]);
        $pending = $service->findPending($grant->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $pending);
        self::assertSame('authorization_pending', $service->poll($grant->deviceCode, null, 'chat')->error);
        $service->approve($pending, $this->user, null, ['time', 'chat', 'tasks']);

        // The account is disabled: the next family's exchange is refused, its credential revoked.
        $this->checker->refuse('u@example.com');
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error);
        self::assertSame([['cred-2', 'chat']], $this->minter->revoked);
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error, 'closed stays denied');

        $this->checker->allow('u@example.com');
        self::assertSame('time', $service->poll($grant->deviceCode)->token['scopeFamily'] ?? null);
        self::assertSame('expired_token', $service->poll($grant->deviceCode, null, 'time')->error);

        // A family unregistered after the approval.
        $without = $this->service(new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider(['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]])]));
        self::assertSame('access_denied', $without->poll($grant->deviceCode, null, 'tasks')->error);
        self::assertSame([], $this->stack->devices->all(), 'every family answered');
        $issued = array_values(array_filter($this->audit(), static fn (string $line): bool => str_starts_with($line, 'token_issued')));
        self::assertSame(['token_issued:time:'], $issued);
    }

    public function testARequestGoneUnderTheLockOrAUserlessRowAnswersSafely(): void
    {
        $service = $this->service();
        $grant   = $service->startFamilies(ClientType::Desktop, 'Laptop', [$this->time(), $this->chat()]);
        $pending = $service->findPending($grant->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $pending);
        $pending->approveFamilies(new stdClass(), ['time' => 'cred-x'], 'device-key');

        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'time')->error, 'an approval with no security user never mints');
        self::assertSame('access_denied', $service->poll($grant->deviceCode, null, 'chat')->error);
    }

    /** Audit ZFZ-L4: credentials minted for tokens never fetched are revoked at expiry (poll) and at purge. */
    public function testUnclaimedCredentialsAreRevokedAtExpiry(): void
    {
        $service = $this->service();
        $multi   = $service->startFamilies(ClientType::Desktop, 'Laptop', [$this->time(), $this->chat(), $this->tasks()]);
        $pending = $service->findPending($multi->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $pending);
        $service->approve($pending, $this->user, null, ['time', 'chat']);
        self::assertSame('time', $service->poll($multi->deviceCode)->token['scopeFamily'] ?? null);

        $single = $service->startFamily(ClientType::Desktop, 'Phone', $this->time());
        $other  = $service->findPending($single->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $other);
        $service->approve($other, $this->user);
        $service->startFamily(ClientType::Desktop, 'Tablet', $this->time()); // never approved

        $this->stack->clock->sleep(601);
        self::assertSame('expired_token', $service->poll($single->deviceCode)->error);
        self::assertSame([['cred-3', 'time']], $this->minter->revoked, 'the single request\'s credential');
        self::assertSame(2, $service->purgeExpired(), 'the multi request and the never-approved one go');
        self::assertSame([['cred-3', 'time'], ['cred-2', 'chat']], $this->minter->revoked, 'only the unfetched family; tasks was never approved');
        self::assertSame([], $this->stack->devices->all());
        self::assertContains('device_denied:chat:device_code_expired', $this->audit());
    }

    /** Audit ZGC-L2 (2.7.1): a store without row locks is purged in batches too; nothing approved is deleted unrevoked. */
    public function testThePurgeRevokesEveryApprovedRequestBatchByBatch(): void
    {
        $service = $this->service();
        foreach (['A', 'B', 'C'] as $name) {
            $grant   = $service->startFamily(ClientType::Desktop, $name, $this->time());
            $pending = $service->findPending($grant->userCode, $this->user);
            self::assertInstanceOf(DeviceAuthorization::class, $pending);
            $service->approve($pending, $this->user);
        }
        $this->stack->clock->sleep(601);

        self::assertSame(0, $this->stack->devices->purgeExpired(), 'the store keeps approved requests');
        self::assertSame(3, $service->purgeExpired(2));
        self::assertSame([['cred-1', 'time'], ['cred-2', 'time'], ['cred-3', 'time']], $this->minter->revoked);
        self::assertSame([], $this->stack->devices->all());
    }

    public function testTheEntityKeepsSingleFamilyRequestsAsBefore(): void
    {
        $single = new DeviceAuthorization('d', 'u', ClientType::Desktop, 'x', ['timer:read'], new DateTimeImmutable('+1 hour'), new DateTimeImmutable());
        $single->offerFamilies([$this->chat(), $this->time()]);
        self::assertFalse($single->isMultiFamily(), 'the first family must be the request\'s own');
        self::assertNull($single->getFamilyCredentialId('time'));
        $single->approve(new stdClass(), 'cred-9');
        self::assertSame('cred-9', $single->getFamilyCredentialId('time'));
        self::assertNull($single->getFamilyCredentialId('chat'));
        self::assertTrue($single->allFamiliesAnswered());
    }

    private function service(?DeviceScopeFamilyRegistry $families = null): DeviceAuthorizationService
    {
        $families ??= $this->registry();

        return new DeviceAuthorizationService(
            $this->stack->devices,
            new ClientCredentialMinterGate($this->minter),
            $this->stack->authService,
            $this->stack->auditor,
            $this->stack->rateLimiter,
            clock: $this->stack->clock,
            accountChecker: new ClientAccountChecker($this->checker, $this->stack->tokens, false),
            families: $families,
            capabilities: new ClientCapabilitiesResolver($this->capabilities, $families),
        );
    }

    /**
     * @param non-empty-list<DeviceScopeRequest> $families
     */
    private function pending(DeviceAuthorizationService $service, array $families): DeviceAuthorization
    {
        $grant   = $service->startFamilies(ClientType::Desktop, 'Laptop', $families);
        $pending = $service->findPending($grant->userCode, $this->user);
        self::assertInstanceOf(DeviceAuthorization::class, $pending);

        return $pending;
    }

    private function registry(): DeviceScopeFamilyRegistry
    {
        return new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider([
            'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']],
            'tasks' => ['label' => 'Tasks', 'scopes' => ['tasks:board' => 'Boards']],
        ])]);
    }

    private function time(): DeviceScopeRequest
    {
        return new DeviceScopeRequest('time', ['timer:read']);
    }

    private function chat(): DeviceScopeRequest
    {
        return new DeviceScopeRequest('chat', ['chat:read']);
    }

    private function tasks(): DeviceScopeRequest
    {
        return new DeviceScopeRequest('tasks', ['tasks:board']);
    }

    /**
     * @return list<string>
     */
    private function audit(): array
    {
        $lines = [];
        foreach ($this->events as $event) {
            if (in_array($event->action, [ClientApiAuditAction::DeviceApproved, ClientApiAuditAction::DeviceDenied, ClientApiAuditAction::TokenIssued], true)) {
                $lines[] = $event->action->value . ':' . $event->scopeFamily . ':' . $event->reason;
            }
        }

        return $lines;
    }
}
