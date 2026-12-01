<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Dto\DeviceCodeGrant;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Port\ClientCredentialMinterGate;
use Nowo\TimeTrackBundle\Repository\DeviceAuthorizationRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmDeviceAuthorizationRepository;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\RevokingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Support\HookClock;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.7.1 (audits ZGC-L1, ZGC-L2, ZGC-I1, ZGC-I7): the expiry of approved device requests against the exchange and
 * the approval, each race played deterministically (a clock hook writes what a concurrent request commits at the worst
 * moment, behind the bundle's entity manager). Up to 2.7.0 the credentials of an expired request were revoked from the
 * unlocked read: a token fetched meanwhile had its credential revoked, an approval committed meanwhile was deleted
 * unrevoked, and a purge revoked at most 500 requests but deleted every expired one. Runs on SQLite and, in the
 * functional and "Load readiness" CI jobs, on MySQL, MariaDB and PostgreSQL.
 */
final class DeviceExpiryRaceTest extends FunctionalTestCase
{
    private RevokingFamilyCredentialMinter $minter;

    private HookClock $clock;

    private DeviceAuthorizationService $devices;

    /** @var list<string> */
    private array $audit = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']]],
                ],
                'credential_issuer' => RecordingFamilyCredentialMinter::class,
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->minter  = new RevokingFamilyCredentialMinter();
        $this->clock   = new HookClock(new NativeClock());
        $this->devices = $this->service($this->clock);

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            if (in_array($event->action, [ClientApiAuditAction::DeviceDenied, ClientApiAuditAction::TokenIssued], true)) {
                $this->audit[] = $event->action->value . ':' . $event->scopeFamily . ':' . $event->credentialId . ':' . $event->reason;
            }
        });
    }

    /** ZGC-L1 (a): a family token fetched after the unlocked read of the expiry keeps its credential. */
    public function testAFamilyFetchedAfterTheUnlockedReadIsNotRevoked(): void
    {
        $grant = $this->approvedMulti();
        $this->expireAll();
        $this->clock->arm([1 => fn () => $this->markFamily($grant, 'chat', DeviceAuthorization::FAMILY_ISSUED)]);

        self::assertSame('expired_token', $this->devices->poll($grant->deviceCode, null, 'time')->error);

        self::assertSame([['cred-1', 'time']], $this->minter->revoked, 'only the family never fetched');
        self::assertSame(['device_denied:time:cred-1:device_code_expired'], $this->audit);
        self::assertSame(0, $this->rows());
    }

    /** ZGC-L1 (b): an approval committed after the unlocked read of the expiry is revoked, never left orphaned. */
    public function testAnApprovalCommittedAfterTheUnlockedReadIsRevoked(): void
    {
        $grant = $this->devices->start(ClientType::Desktop, 'Laptop');
        $this->expireAll();
        $this->clock->arm([1 => fn () => $this->approveBehind($grant, 'cred-late')]);

        self::assertSame('expired_token', $this->devices->poll($grant->deviceCode)->error);

        self::assertSame([['cred-late', 'time']], $this->minter->revoked);
        self::assertSame(0, $this->rows());
    }

    /** ZGC-L1: a family request that expired between the unlocked read and its lock mints nothing and revokes. */
    public function testAFamilyExchangeThatExpiredBeforeItsLockMintsNothing(): void
    {
        $grant = $this->approvedMulti();
        $this->bundleEntityManager()->clear();
        $this->clock->arm([1 => fn () => $this->expireAll(false)]);

        self::assertSame('expired_token', $this->devices->poll($grant->deviceCode, null, 'chat')->error);

        self::assertSame([['cred-1', 'time'], ['cred-2', 'chat']], $this->minter->revoked);
        self::assertSame(0, $this->tokens(), 'no token after the expiry');
        self::assertSame(0, $this->rows());
    }

    /**
     * ZGC-L1: `markConsumed()` refuses a request that expired after the unlocked read. Since 2.8.0 (audit ZGG-I3) the
     * exchange expires it at once (removed, its credential revoked), not at a later purge.
     */
    public function testASingleExchangeAfterTheExpiryMintsNothingAndRevokesAtOnce(): void
    {
        $grant = $this->devices->start(ClientType::Desktop, 'Laptop');
        $this->approve($grant, null);
        $this->bundleEntityManager()->clear();
        $this->clock->arm([1 => fn () => $this->expireAll(false)]);

        self::assertSame('expired_token', $this->devices->poll($grant->deviceCode)->error);
        self::assertSame(0, $this->tokens());
        self::assertSame([['cred-1', 'time']], $this->minter->revoked);
        self::assertSame(0, $this->rows(), 'expired at once');

        self::assertSame(0, $this->devices->purgeExpired());
        self::assertSame([['cred-1', 'time']], $this->minter->revoked, 'never revoked twice');
    }

    /** ZGC-L1: a request approved while the purge runs is kept by its `DELETE` and revoked by the next purge. */
    public function testAnApprovalCommittedDuringThePurgeIsKeptForTheNextOne(): void
    {
        $approved = $this->devices->start(ClientType::Desktop, 'Laptop');
        $this->approve($approved, null);
        $pending = $this->devices->start(ClientType::Desktop, 'Phone');
        $this->expireAll();
        $this->clock->arm([1 => fn () => $this->approveBehind($pending, 'cred-late')]);

        self::assertSame(1, $this->devices->purgeExpired(), 'the approved request only');
        self::assertSame([['cred-1', 'time']], $this->minter->revoked);
        self::assertSame(1, $this->rows(), 'the approval committed meanwhile is not deleted unrevoked');

        self::assertSame(1, $this->devices->purgeExpired());
        self::assertSame([['cred-1', 'time'], ['cred-late', 'time']], $this->minter->revoked);
        self::assertSame(0, $this->rows());
    }

    /** ZGC-I1: two expiries of one request (a poll and a purge) revoke and audit once: the first lock wins. */
    public function testTwoExpiriesOfOneRequestRevokeOnce(): void
    {
        $grant = $this->devices->start(ClientType::Desktop, 'Laptop');
        $this->approve($grant, null);
        $this->expireAll();
        $purge = $this->service(new NativeClock());
        $this->clock->arm([1 => static fn (): int => $purge->purgeExpired()]);

        self::assertSame('expired_token', $this->devices->poll($grant->deviceCode)->error);

        self::assertSame([['cred-1', 'time']], $this->minter->revoked);
        self::assertSame(['device_denied:time:cred-1:device_code_expired'], $this->audit);
    }

    /** ZGC-L2 / ZGC-I2: every expired approved request is revoked, batch after batch, before any is deleted. */
    public function testThePurgeRevokesEveryApprovedRequestInBatches(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->approve($this->devices->start(ClientType::Desktop, $name), null);
        }
        $this->devices->start(ClientType::Desktop, 'never approved');
        $this->expireAll();
        $repository = self::getContainer()->get(DeviceAuthorizationRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmDeviceAuthorizationRepository::class, $repository);
        self::assertCount(2, $repository->findExpiredApproved(2));
        self::assertCount(2, $repository->findExpiredApprovedIds(2));

        self::assertSame(4, $this->devices->purgeExpired(2));

        $revoked = $this->minter->revoked;
        sort($revoked);
        self::assertSame([['cred-1', 'time'], ['cred-2', 'time'], ['cred-3', 'time']], $revoked, 'same expiry: any order');
        self::assertSame(0, $this->rows());
        self::assertSame(0, $this->devices->purgeExpired());
    }

    /** Since 2.8.0 (audit ZGG-I2): a refused exchange removes the request under its lock, then audits and revokes once. */
    public function testARefusedExchangeAuditsAndRevokesOnce(): void
    {
        $grant = $this->devices->startFamily(ClientType::Desktop, 'Laptop', new DeviceScopeRequest('chat', ['chat:read']));
        $this->approve($grant, null);
        $this->bundleEntityManager()->clear();
        $refusing = ServiceCopy::with($this->devices, ['families' => new DeviceScopeFamilyRegistry()]);

        self::assertSame('access_denied', $refusing->poll($grant->deviceCode)->error);
        self::assertSame(['device_denied:chat:cred-1:' . DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE], $this->audit);
        self::assertSame([['cred-1', 'chat']], $this->minter->revoked);
        self::assertSame(0, $this->rows());
    }

    /**
     * Since 2.8.0 (audit ZGG-I2): two polls refused at once — the other one removed the request between this poll's
     * unlocked read and its lock — audit and revoke only once (the other's), never twice.
     */
    public function testAConcurrentlyRefusedExchangeIsNotAuditedTwice(): void
    {
        $grant = $this->devices->startFamily(ClientType::Desktop, 'Laptop', new DeviceScopeRequest('chat', ['chat:read']));
        $this->approve($grant, null);
        $this->bundleEntityManager()->clear();
        $refusing = ServiceCopy::with($this->devices, ['families' => new DeviceScopeFamilyRegistry()]);
        $this->clock->arm([1 => fn (): int|string => $this->entityManager()->getConnection()->executeStatement('DELETE FROM time_track_device_codes')]);

        self::assertSame('access_denied', $refusing->poll($grant->deviceCode)->error);
        self::assertSame([], $this->audit, 'the request that removed it audited it');
        self::assertSame([], $this->minter->revoked);
        self::assertSame(0, $this->rows());
    }

    private function service(HookClock|NativeClock $clock): DeviceAuthorizationService
    {
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);

        return ServiceCopy::with($devices, ['credentialIssuer' => new ClientCredentialMinterGate($this->minter), 'clock' => $clock]);
    }

    private function approvedMulti(): DeviceCodeGrant
    {
        $grant = $this->devices->startFamilies(ClientType::Desktop, 'Laptop', [new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read'])]);
        $this->approve($grant, ['time', 'chat']);

        return $grant;
    }

    /**
     * @param list<string>|null $families
     */
    private function approve(DeviceCodeGrant $grant, ?array $families): void
    {
        $this->devices->approve($this->request($grant), $this->user, null, $families);
    }

    private function request(DeviceCodeGrant $grant): DeviceAuthorization
    {
        $request = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($grant->deviceCode)]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);

        return $request;
    }

    /**
     * Every request expired an hour ago, written behind the bundle's manager. `$reread`: the manager forgets what it
     * read (the next read sees the expiry); otherwise it keeps its older copy (a read made before the expiry).
     */
    private function expireAll(bool $reread = true): void
    {
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_device_codes SET expires_at = ?', [(new DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);
        if ($reread) {
            $this->bundleEntityManager()->clear();
        }
    }

    /** A concurrent approval committed behind the bundle's manager. */
    private function approveBehind(DeviceCodeGrant $grant, string $credentialId): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE time_track_device_codes SET status = ?, user_id = ?, credential_id = ? WHERE device_code_hash = ?',
            ['approved', $this->user->getId(), $credentialId, DeviceAuthorizationService::hash($grant->deviceCode)],
        );
    }

    /** A concurrent exchange of one family committed behind the bundle's manager. */
    private function markFamily(DeviceCodeGrant $grant, string $family, string $state): void
    {
        $connection = $this->entityManager()->getConnection();
        $hash       = DeviceAuthorizationService::hash($grant->deviceCode);
        $families   = json_decode((string) $connection->fetchOne('SELECT families FROM time_track_device_codes WHERE device_code_hash = ?', [$hash]), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($families);
        foreach ($families as $index => $entry) {
            if (is_array($entry) && ($entry['family'] ?? null) === $family) {
                $families[$index]['state'] = $state;
            }
        }
        $connection->executeStatement('UPDATE time_track_device_codes SET families = ? WHERE device_code_hash = ?', [json_encode($families, JSON_THROW_ON_ERROR), $hash]);
    }

    private function rows(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_device_codes');
    }

    private function tokens(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens');
    }
}
