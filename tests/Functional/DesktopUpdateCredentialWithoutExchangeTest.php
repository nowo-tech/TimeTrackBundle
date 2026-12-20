<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\PlainDeviceClientTokenStore;
use Nowo\TimeTrackBundle\Tests\Support\RecordingCredentialClientTokenStore;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TimeTrackBundle\Tests\Support\StatelessCredentialClientTokenStore;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function count;
use function hash;

/**
 * Since 2.12.0: desktop update credentials without the device token exchange (no device cascade): a sign-out still
 * keeps the credential, and revoking the device's time session by its id ends it through the token revoker: in one unit
 * with the session (audits ZNE-L3, ZNE-v-L1) and with the feature off too (audit ZNE-L2).
 */
final class DesktopUpdateCredentialWithoutExchangeTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['client_api' => ['update_credential' => ['enabled' => true]]];
    }

    public function testSignOutKeepsItAndRevokingTheSessionEndsIt(): void
    {
        [$session, $update] = $this->signIn();
        $this->api('POST', '/api/time-track/v1/logout', null, $session);
        self::assertResponseStatusCodeSame(204);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update));

        [$session, $update] = $this->signIn();
        $sessionId          = (string) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM time_track_client_tokens WHERE token_hash = ?', [hash('sha256', $session)]);
        $revoker            = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($sessionId, $this->user));

        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = ?', [DesktopUpdateCredentials::FAMILY]), 'the first device keeps its own');
    }

    public function testRemovingTheDeviceWhileTheFeatureIsOffStillEndsIt(): void
    {
        [$session, $update] = $this->signIn();
        $off                = ServiceCopy::with($this->revoker(), ['updateCredentials' => ServiceCopy::with($this->service(), ['enabled' => false])]);
        self::assertSame(ClientSessionRevocation::Revoked, $off->revokeById($this->sessionId($session), $this->user));

        // Turned on again: the credential of the removed device is gone.
        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());

        // A store without the device capability never issued one: nothing to do while off.
        self::assertSame(0, ServiceCopy::with($this->service(), ['enabled' => false, 'tokens' => new InMemoryClientTokenRepository()])->revokeForDevice('1', 'device', null));
    }

    public function testTheSessionAndItsCredentialEndInOneUnit(): void
    {
        [$session, $update] = $this->signIn();
        $doctrine           = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $failing           = new PlainDeviceClientTokenStore($doctrine);
        $failing->failUnit = true;
        $revoker           = ServiceCopy::with($this->revoker(), ['updateCredentials' => ServiceCopy::with($this->service(), ['tokens' => $failing])]);

        try {
            $revoker->revokeById($this->sessionId($session), $this->user);
            self::fail('the unit fails');
        } catch (TransientStorageFailure) {
        }
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update), 'nothing committed: both still there');

        $failing->failUnit = false;
        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($this->sessionId($session), $this->user), 'the retry finds the session');
        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());
        self::assertSame(ClientSessionRevocation::NotFound, $revoker->revokeById($this->sessionId($session), $this->user));
    }

    public function testAnIssueRacingTheRevocationMintsNothing(): void
    {
        [$session] = $this->signIn();
        $doctrine  = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        // The late issue read the session before the revocation committed...
        $late        = new PlainDeviceClientTokenStore($doctrine);
        $late->stale = $doctrine->findValidByTokenHash(hash('sha256', $session));
        self::assertNotNull($late->stale);
        self::assertSame(ClientSessionRevocation::Revoked, $this->revoker()->revokeById($this->sessionId($session), $this->user));

        // ... and finds the row gone under the lock: no credential outlives the session.
        self::assertNull(ServiceCopy::with($this->service(), ['tokens' => $late])->issueFor($session, null, null));
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = ?', [DesktopUpdateCredentials::FAMILY]));

        // A store without the device capability: the revoker deletes the session itself.
        [$other] = $this->signIn();
        $plain   = ServiceCopy::with($this->service(), ['tokens' => new InMemoryClientTokenRepository()]);
        self::assertNull($plain->endSession(new ClientSessionRecord('id', '1', null, ClientType::Desktop)));
        self::assertSame(ClientSessionRevocation::Revoked, ServiceCopy::with($this->revoker(), ['updateCredentials' => $plain])->revokeById($this->sessionId($other), $this->user));
    }

    /**
     * Audit ZNE-v2-I1 (2.12.1): without the device cascade, `revokeByCredential()` is one unit in the issue's lock
     * order: the credential's time session rows locked first (never its update credential row), then the credential's
     * rows deleted, then read again with a locking read and what another unit committed meanwhile deleted by id.
     */
    public function testACredentialRevocationLocksTheSessionRowsFirstAndDeletesWhatCommittedMeanwhile(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $credential = 'app-cred-revoked';
        $session    = $auth->issueToken($this->user, ClientType::Desktop, $credential)['token'];
        $update     = $this->service()->issueFor($session, null, null)['token'] ?? self::fail('an update credential is issued');
        $sessionId  = $this->sessionId($session);
        $connection = $this->entityManager()->getConnection();
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE credential_id = ?', [$credential]), 'the session and its update credential share the credential id');
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $store              = new RecordingCredentialClientTokenStore($doctrine);
        $store->afterDelete = function () use ($auth, $credential): void {
            // Committed by another unit after the DELETE's snapshot (PostgreSQL READ COMMITTED).
            $auth->issueToken($this->user, ClientType::Desktop, $credential);
        };
        $revoker = ServiceCopy::with($this->revoker(), ['tokens' => $store]);

        self::assertSame(3, $revoker->revokeByCredential($credential, $this->user));
        self::assertSame(['inTransaction', 'findSessionsByCredentialId', 'lockRowById:' . $sessionId, 'removeByCredentialId', 'lockSessionsByCredentialId', 'removeByIds:1'], $store->calls);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE credential_id = ?', [$credential]));
        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());

        // Nothing left to read again: no second delete.
        $store->calls       = [];
        $store->afterDelete = null;
        self::assertSame(0, $revoker->revokeByCredential($credential, $this->user));
        self::assertSame(['inTransaction', 'findSessionsByCredentialId', 'removeByCredentialId', 'lockSessionsByCredentialId'], $store->calls);

        // A store without the credential's locking read keeps the single statement.
        $plain = new InMemoryClientTokenRepository();
        $plain->save(new ClientToken(hash('sha256', 'plain'), new DateTimeImmutable('+1 day'), $this->user, ClientType::Desktop, null, $credential));
        self::assertSame(1, ServiceCopy::with($this->revoker(), ['tokens' => $plain])->revokeByCredential($credential, $this->user));
        self::assertNull($plain->findValidByTokenHash(hash('sha256', 'plain')));
    }

    /**
     * Audit ZNJ-L1 (2.12.1): outside the caller's transaction a transient failure of the credential removal unit (MariaDB
     * 11.6.2+ error 1020, a deadlock) is replayed up to three attempts in all; inside it, it is rethrown at once.
     */
    public function testACredentialRemovalFailureIsReplayedOutsideTheCallersTransactionOnly(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $store   = new RecordingCredentialClientTokenStore($doctrine);
        $revoker = ServiceCopy::with($this->revoker(), ['tokens' => $store]);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-retry');

        // Fails once, then succeeds: the replay deletes the token.
        $store->failUnits = 1;
        self::assertSame(1, $revoker->revokeByCredential('app-cred-retry', $this->user));
        self::assertSame(2, $this->made($store->calls, 'inTransaction'));

        // Fails on every attempt: the last failure reaches the caller after three attempts.
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-retry');
        $store->calls     = [];
        $store->failUnits = 5;
        $this->assertTransient(static fn (): int => $revoker->revokeByCredential('app-cred-retry'));
        self::assertSame(ClientTokenRevoker::CREDENTIAL_ATTEMPTS, $this->made($store->calls, 'inTransaction'));

        // Inside the caller's transaction: rethrown at once, nothing replayed.
        $connection       = $this->bundleEntityManager()->getConnection();
        $store->calls     = [];
        $store->failUnits = 1;
        $connection->beginTransaction();
        try {
            $this->assertTransient(static fn (): int => $revoker->revokeByCredential('app-cred-retry'));
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
        }
        self::assertSame(1, $this->made($store->calls, 'inTransaction'));
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE credential_id = 'app-cred-retry'"), 'nothing committed');

        // Since 2.12.2 (audit ZNJ-v-I1): a store that cannot say whether a transaction is open is never replayed (it
        // might be inside the caller's transaction), as issueFor() treats it.
        $stateless        = ServiceCopy::with($this->revoker(), ['tokens' => new StatelessCredentialClientTokenStore($store)]);
        $store->calls     = [];
        $store->failUnits = 1;
        $this->assertTransient(static fn (): int => $stateless->revokeByCredential('app-cred-retry'));
        self::assertSame(1, $this->made($store->calls, 'inTransaction'));
        self::assertSame(1, $stateless->revokeByCredential('app-cred-retry'), 'the caller retries');
    }

    /**
     * @param callable(): int $call
     */
    private function assertTransient(callable $call): void
    {
        try {
            $call();
            self::fail('a transient failure');
        } catch (TransientStorageFailure) {
        }
    }

    /**
     * @param list<string> $calls
     */
    private function made(array $calls, string $call): int
    {
        return count(array_filter($calls, static fn (string $made): bool => $made === $call));
    }

    private function sessionId(string $session): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM time_track_client_tokens WHERE token_hash = ?', [hash('sha256', $session)]);
    }

    private function revoker(): ClientTokenRevoker
    {
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);

        return $revoker;
    }

    private function service(): DesktopUpdateCredentials
    {
        $service = self::getContainer()->get(DesktopUpdateCredentials::class);
        self::assertInstanceOf(DesktopUpdateCredentials::class, $service);

        return $service;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function signIn(): array
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsString($body['token'] ?? null);
        self::assertIsString($body['update_credential'] ?? null);

        return [$body['token'], $body['update_credential']];
    }

    private function updater(string $bearer): ClientUpdaterAccess|Response
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard->authenticateUpdater(Request::create('/updates', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'REMOTE_ADDR' => '203.0.113.9']));
    }
}
