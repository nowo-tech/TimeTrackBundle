<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\ClientApi;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Dto\DevicePollResult;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Port\Internal\TaskProviderInterface;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\ClientApiStack;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\Tests\Support\ScriptedDeviceAuthorizationRepository;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

use function bin2hex;
use function random_bytes;

/**
 * Since 2.8.0 (audit ZGG): the expiry purge of approved device requests on custom stores — the loop guard (L1), one
 * failing audit not stopping the revocations (I1) and a busy row skipped by the capacity check of `device/code` (I4).
 */
final class DevicePurgeGuardTest extends TestCase
{
    public function testAStoreThatDoesNotDeleteEndsThePurge(): void
    {
        [$service, $store] = $this->service();
        $store->softDelete = true;
        $store->rows       = [$this->expired('a'), $this->expired('b')];

        // Batches of one: the second batch returns the request already handled, which ends the run.
        self::assertSame(1, $service->purgeExpired(1));
        self::assertSame(1, $store->removals);
    }

    public function testAStoreThatNeverRunsDryStopsAtTheBatchCap(): void
    {
        [$service, $store] = $this->service();
        $store->endless    = true;

        self::assertSame(DeviceAuthorizationService::PURGE_MAX_BATCHES, $service->purgeExpired(1));
    }

    public function testAFailingAuditDoesNotStopThePurge(): void
    {
        [$service, $store, $stack, $logger] = $this->service();
        $store->rows                        = [$this->expired('a'), $this->expired('b')];
        $stack->dispatcher->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event): void {
            if ($event->action === ClientApiAuditAction::DeviceDenied) {
                throw new RuntimeException('audit store down');
            }
        });

        self::assertSame(2, $service->purgeExpired());
        self::assertSame([], $store->rows);
        self::assertContains('TimeTrack could not audit or revoke the credential of an expired device request; revoke it in the host.', $logger->messages());
    }

    public function testTheCapacityCheckSkipsABusyRequestButAnExplicitPurgeFails(): void
    {
        [$service, $store, , $logger] = $this->service();
        $store->rows                  = [$this->expired('a'), $this->expired('b')];
        $store->busy                  = [$store->rows[0]->getId()];
        $store->busyPurge             = true;

        $grant = $service->start(ClientType::Desktop, 'Laptop');
        self::assertNotSame('', $grant->deviceCode, 'the unrelated caller still gets its code');
        self::assertCount(2, $store->rows, 'the busy one is left for later, the new one saved');
        self::assertContains('TimeTrack left an expired device request to a later purge (busy).', $logger->messages());
        self::assertContains('TimeTrack left expired device requests to a later purge (busy).', $logger->messages());

        $this->expectException(TransientStorageFailure::class);
        $service->purgeExpired();
    }

    /** Audit ZGZ-I4: a raw DBAL lock wait of the store's bulk delete is skipped by the capacity purge too. */
    public function testTheCapacityCheckSkipsARawRetryableBulkDelete(): void
    {
        [$service, $store, , $logger] = $this->service();
        $store->busyPurgeRaw          = true;

        self::assertNotSame('', $service->start(ClientType::Desktop, 'Laptop')->deviceCode);
        self::assertContains('TimeTrack left expired device requests to a later purge (busy).', $logger->messages());
    }

    public function testAnExplicitPurgeFailsOnABusyBulkDelete(): void
    {
        [$service, $store] = $this->service();
        $store->busyPurge  = true;

        $this->expectException(TransientStorageFailure::class);
        $service->purgeExpired();
    }

    /** An approved request whose user is not a security user (a host store's own object) is never exchanged. */
    public function testAnApprovalWithoutASecurityUserIsNotExchanged(): void
    {
        $stack   = new ClientApiStack($this->createStub(ClientAuthenticatorInterface::class), $this->createStub(TaskProviderInterface::class));
        $request = new DeviceAuthorization(DeviceAuthorizationService::hash('device-code-1'), 'user-1', ClientType::Desktop, 'Device', ['timer:read'], new DateTimeImmutable('2026-11-02 10:10:00'), new DateTimeImmutable('2026-11-02 10:00:00'));
        $request->approve(new stdClass(), 'cred-1');
        $stack->devices->save($request);

        self::assertSame(DevicePollResult::EXPIRED, $stack->deviceService->poll('device-code-1')->error);
    }

    /**
     * @return array{0: DeviceAuthorizationService, 1: ScriptedDeviceAuthorizationRepository, 2: ClientApiStack, 3: RecordingLogger}
     */
    private function service(): array
    {
        $stack   = new ClientApiStack($this->createStub(ClientAuthenticatorInterface::class), $this->createStub(TaskProviderInterface::class));
        $logger  = new RecordingLogger();
        $store   = new ScriptedDeviceAuthorizationRepository(fn (): DeviceAuthorization => $this->expired('x'));
        $service = ServiceCopy::with($stack->deviceService, ['repository' => $store, 'logger' => $logger]);

        return [$service, $store, $stack, $logger];
    }

    /**
     * An approved request that expired an hour ago, with a credential minted for it.
     */
    public function expired(string $name): DeviceAuthorization
    {
        $request = new DeviceAuthorization('hash-' . $name . bin2hex(random_bytes(4)), 'user-' . $name, ClientType::Desktop, 'Device ' . $name, ['timer:read'], new DateTimeImmutable('2026-11-02 09:00:00'), new DateTimeImmutable('2026-11-02 08:50:00'));
        $request->approve(new TestUser('u-1', 'u@example.com'), 'cred-' . $name);

        return $request;
    }
}
