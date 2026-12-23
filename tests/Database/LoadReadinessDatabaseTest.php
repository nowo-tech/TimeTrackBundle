<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\EventSubscriber\StorageFailureSubscriber;
use Nowo\TimeTrackBundle\Exception\DeviceExchangeRefusedException;
use Nowo\TimeTrackBundle\Exception\PeriodLockedException;
use Nowo\TimeTrackBundle\Exception\TimeEntryCorrectionException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryQueryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Functional\DeviceIndexSchemaTest;
use Nowo\TimeTrackBundle\Tests\Functional\FunctionalTestCase;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedWorkingCalendar;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\ConflictCode;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_fill;
use function array_map;
use function fclose;
use function fwrite;
use function json_decode;
use function microtime;
use function proc_close;
use function proc_open;
use function sprintf;
use function stream_get_contents;
use function usleep;

use const DATE_ATOM;
use const PHP_BINARY;
use const STDERR;

/**
 * 1.27.0 (Beacon spec 239): lock waits and concurrent processes on a real server (MySQL 8.4, MariaDB 11.4 and since 2.12.1 11.8, PostgreSQL 16; CI job
 * "Load readiness", run with `--fail-on-skipped`). Skipped on SQLite.
 *
 * - A lock wait answers 409 + Retry-After (1.26: the raw lock wait timeout, a 500).
 * - Two processes adding ledger lines for one owner at once all chain (1.26: lines refused as `conflict`).
 * - Two processes starting timers for one user at once never detach the application's entities (1.26: every lost start
 *   reset the application's manager).
 * - 1.36.0: two processes starting timers without a task for one user leave exactly one running.
 * - 1.34.0: two processes revoking the same client sessions by id revoke each once; a revocation behind a row lock
 *   fails with nothing committed (CONFLICT_001) and the retry revokes.
 * - 1.40.0: two processes correcting one entry by id with the version they read never lose an update (every lost race
 *   is `conflict`); a correction behind the owner's lock fails with nothing committed and the retry corrects; two
 *   processes revoking the same sessions through `revokeSession()` revoke each once.
 * - 2.5.0: a void behind the owner's lock answers 409 + `CONFLICT_001` with nothing written; the retry voids.
 * - 2.7.1: a purge in another process racing an uncommitted approval of an expired device request never deletes it
 *   unrevoked.
 * - 2.9.0: two processes exchanging the same time token at once mint one family token (the other answers
 *   `exchange_in_progress`); an exchange behind the time token's row lock fails with nothing minted; two processes voiding
 *   the same imported entries in bulk void each exactly once (one revision each); audit ZHK-L1: a sign-out while another
 *   process's exchange holds the time token's lock waits for it and ends the tokens it committed.
 * - 2.10.0 (audit ZHP-L1): a revocation inside a host transaction with an older snapshot still ends the token another
 *   process's exchange committed since; two processes ending disjoint devices of one owner never deadlock; the device's
 *   locking read leaves the owner's other devices free (EXPLAIN printed, the device index asserted on MySQL / MariaDB).
 * - 2.10.1 (audit ZHS-1): `revokeByCredential()` inside a host transaction with an older snapshot still finds a time
 *   session issued since and ends the token its device's exchange committed; the credential's locking read takes the
 *   credential's rows only (EXPLAIN printed, the credential index asserted on MySQL / MariaDB).
 * - 2.12.1 (audit ZNE-v2-I1): `revokeByCredential()` without the device cascade waits for a desktop update credential
 *   issue that holds the session's row lock and deletes the credential it committed.
 */
final class LoadReadinessDatabaseTest extends FunctionalTestCase
{
    private AppUser $approver;

    protected static function timeTrackConfig(): array
    {
        return [
            'manual_entries' => ['enabled' => true],
            'timesheets'     => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class],
            'working_time'   => ['enabled' => true, 'calendar_provider' => FixedWorkingCalendar::class],
            // Since 2.9.0: as the worker kernel (the device token exchange, voidable imports).
            'client_api' => [
                'device_flow'       => ['enabled' => true, 'exchange' => ['enabled' => true], 'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]]],
                'credential_issuer' => RecordingFamilyCredentialMinter::class,
            ],
            'imports' => ['voidable' => true],
        ];
    }

    protected function setUp(): void
    {
        if (FunctionalKernel::databaseUrl() === 'sqlite:///:memory:') {
            self::markTestSkipped('Set TIME_TRACK_TEST_DATABASE_URL to a MySQL or PostgreSQL database.');
        }
        parent::setUp();
        $this->approver = $this->createUser('boss@example.com');
    }

    public function testALockWaitAnswers409WithRetryAfter(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token   = (string) $auth->issueToken($this->user, ClientType::Desktop, null, [ClientScope::EntriesWrite])['token'];
        $start   = (new DateTimeImmutable('today -2 days'))->setTime(9, 0);
        $payload = ['taskId' => 'task-1', 'startedAt' => $start->format(DATE_ATOM), 'endedAt' => $start->modify('+1 hour')->format(DATE_ATOM), 'source' => 'manual'];
        $this->shortLockWait($this->entityManager()->getConnection());

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        $blocker->executeQuery('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$this->user->getId()]);
        try {
            $body = $this->api('POST', '/api/time-track/entries', $payload, $token, ['HTTP_IDEMPOTENCY_KEY' => 'lock-1']);
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Retry-After', '1');
        self::assertSame('unavailable', $body['error'] ?? null);
        self::assertSame('CONFLICT_001', $body['code'] ?? null, 'REQ-RUNTIME-003 rule 6: nothing committed');
        self::assertFalse($this->entityManager()->getConnection()->isTransactionActive(), 'the connection is back at its entry level');
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));

        $this->api('POST', '/api/time-track/entries', $payload, $token, ['HTTP_IDEMPOTENCY_KEY' => 'lock-1']);
        self::assertResponseStatusCodeSame(201, 'the retry succeeds');
    }

    /**
     * 2.5.0 (UXA-20, REQ-RUNTIME-003 rule 6): `POST entries/{id}/void` waiting on the owner's lock answers 409 +
     * `CONFLICT_001` + Retry-After with nothing written (no mark, no revision), the connection back at its entry level and
     * the application's user still managed (the entity manager is never cleared, reset or closed); the retry voids.
     */
    public function testAVoidBehindTheOwnersLockAnswers409AndTheRetryVoids(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($this->user, ClientType::Desktop, null, [ClientScope::EntriesWrite])['token'];
        $start = (new DateTimeImmutable('today -2 days'))->setTime(9, 0);
        $entry = new TimeEntry($this->user, 'task-1', 'Task', null, $start, $start->modify('+40 seconds'), 40, TimeEntrySource::Desktop);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();
        $this->shortLockWait($this->entityManager()->getConnection());

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        $blocker->executeQuery('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$this->user->getId()]);
        try {
            $body = $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token);
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Retry-After', '1');
        self::assertSame(['unavailable', 'CONFLICT_001'], [$body['error'] ?? null, $body['code'] ?? null]);
        self::assertFalse($this->entityManager()->getConnection()->isTransactionActive(), 'the connection is back at its entry level');
        self::assertTrue($this->entityManager()->isOpen());
        self::assertTrue($this->entityManager()->contains($this->user), 'the application\'s user stays managed');
        $conn = $this->entityManager()->getConnection();
        self::assertSame([null, 0], [$conn->fetchOne('SELECT voided_at FROM time_track_entries'), (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions')], 'nothing written');

        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token);
        self::assertResponseIsSuccessful('the retry voids');
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'));
    }

    /**
     * QO-L3 (1.31.0): while an import plans (reads the stored rows, checks the period locks) and writes, another
     * connection cannot take the owner's row lock: the import holds it, so a submit or approval of that owner waits.
     */
    public function testAnImportHoldsTheOwnersWriteLockWhilePlanningAndWriting(): void
    {
        $other = $this->otherConnection();
        $held  = [];
        $id    = $this->user->getId();
        $probe = static function () use ($other, $id): bool {
            try {
                $other->executeQuery('SELECT id FROM app_user WHERE id = ? FOR UPDATE NOWAIT', [$id]);

                return false;
            } catch (DbalException) {
                return true; // The lock is held by the import.
            }
        };
        $scopes = $this->createStub(TimesheetScopeProviderInterface::class);
        $scopes->method('scopeKeyForTask')->willReturnCallback(static function () use ($probe, &$held): string {
            $held[] = $probe();

            return '';
        });
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, $repository);
        $guard = self::getContainer()->get(PeriodLockGuard::class);
        self::assertInstanceOf(PeriodLockGuard::class, $guard);
        $start = new DateTimeImmutable('2026-03-02 09:00:00');

        try {
            (new ImportedTimeEntryWriter($repository, periodLockGuard: $guard, scopeProvider: $scopes))
                ->upsert($this->user, new ImportedTimeEntryData('clickup:wave', 'e-1', 'task-1', 'T', 'board-1', $start, $start->modify('+1 hour'), 3600));
            self::assertSame([true], $held, 'the owner row was locked while the import planned');
            self::assertFalse($probe(), 'and free again once it committed');
        } finally {
            $other->close();
        }
    }

    public function testTwoProcessesAddingLedgerLinesForOneOwnerAllChain(): void
    {
        $reports = $this->workers('ledger', 15, 2);

        foreach ($reports as $report) {
            self::assertSame(15, $report['ok'], 'no line refused: ' . json_encode($report));
        }
        $rows = $this->entityManager()->getConnection()->fetchAllAssociative('SELECT hash, prev_hash FROM time_track_balance_ledger');
        self::assertCount(30, $rows);
        $previous = array_map(static fn (array $row): string => (string) $row['prev_hash'], $rows);
        self::assertSame($previous, array_unique($previous), 'no fork: every line follows a different one');
    }

    public function testTwoProcessesStartingTimersForOneUserNeverDetachTheApplicationsEntities(): void
    {
        $reports = $this->workers('start', 25, 2);

        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(0, $report['detached'], 'a lost start never resets the application\'s manager');
        }
        self::assertLessThanOrEqual(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_active_timers'));
    }

    /**
     * 1.36.0 (REQ-RUNTIME-003, Beacon spec 250): two processes starting timers without a task for one user at the same
     * moment, again and again: exactly one start wins, every other one is refused as `running` (no error, nothing
     * detached), and one timer without a task runs.
     */
    public function testTwoProcessesStartingTimersWithoutATaskLeaveOnlyOneRunning(): void
    {
        $reports = $this->workers('start-without-task', 10, 2);

        $won = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(0, $report['detached']);
            $won += $report['ok'];
            self::assertSame(10 - $report['ok'], $report['refused']['running'] ?? 0);
        }
        self::assertSame(1, $won, 'one start wins');
        $connection = $this->entityManager()->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_active_timers'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_active_timers WHERE task_id IS NULL AND scope_key = ?', ['org-a']));
    }

    /**
     * 1.34.0 (REQ-RUNTIME-003): two processes revoking the same sessions by id at once — each session is revoked exactly
     * once, the loser answers not_found (no error, nothing detached from the application's manager).
     */
    public function testTwoProcessesRevokingTheSameSessionsRevokeEachOnce(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        for ($i = 0; $i < 20; ++$i) {
            $auth->issueToken($this->user, ClientType::Desktop, 'app-password-' . $i);
        }

        $reports = $this->workers('revoke', 20, 2);

        $revoked = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(0, $report['detached']);
            self::assertSame(20, $report['ok'] + ($report['refused']['not_found'] ?? 0));
            $revoked += $report['ok'];
        }
        self::assertSame(20, $revoked, 'every session revoked exactly once');
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * 1.34.0 (REQ-RUNTIME-003 rule 6): a revocation that waits on a locked session row fails with nothing committed
     * (CONFLICT_001, retry safe), the token still works, and the retry revokes it.
     */
    public function testARevocationBehindALockFailsWithNothingCommittedAndTheRetryRevokes(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        $token = (string) $auth->issueToken($this->user, ClientType::Desktop, 'app-password-lock')['token'];
        $id    = (string) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM time_track_client_tokens');
        $this->shortLockWait($this->entityManager()->getConnection());

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        $blocker->executeQuery('SELECT id FROM time_track_client_tokens WHERE id = ? FOR UPDATE', [$id]);
        $failure = null;
        try {
            $revoker->revokeById($id, $this->user);
        } catch (TransientStorageFailure $exception) {
            $failure = $exception;
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }

        self::assertInstanceOf(TransientStorageFailure::class, $failure, 'the lock wait surfaces as a transient failure on every platform');
        self::assertFalse(StorageFailureSubscriber::committed($failure), 'a bundle route would answer 409 + Retry-After');
        self::assertFalse($this->entityManager()->getConnection()->isTransactionActive(), 'the connection is back at its entry level');
        self::assertSame(ConflictCode::RetrySafe, ConflictCode::forFailure($failure));
        self::assertSame(ConflictCode::from('CONFLICT_001'), ConflictCode::forFailure($failure));
        self::assertTrue($this->entityManager()->isOpen(), 'the application\'s manager is left open');
        $this->api('GET', '/api/time-track/me', null, $token);
        self::assertResponseStatusCodeSame(200, 'nothing was committed: the session still works');

        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($id, $this->user), 'the retry succeeds');
        $this->api('GET', '/api/time-track/me', null, $token);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * 1.40.0 (REQ-RUNTIME-003 rule 4, optimistic version): two processes increment a metadata counter of one entry by
     * read-version-write at the same moment. Every success is counted in the row (no lost update); every lost race is the
     * domain answer `conflict` (or a transient failure with nothing committed); no error, nothing detached.
     */
    public function testTwoProcessesCorrectingOneEntryNeverLoseAnUpdate(): void
    {
        $start = (new DateTimeImmutable('today -2 days'))->setTime(9, 0);
        $this->entityManager()->persist(new TimeEntry($this->user, 'task-1', 'Task', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web));
        $this->entityManager()->flush();

        $reports = $this->workers('correct', 15, 2);

        $won = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(0, $report['detached']);
            self::assertSame(15, $report['ok'] + ($report['refused']['conflict'] ?? 0) + ($report['refused']['transient'] ?? 0), (string) json_encode($report));
            $won += $report['ok'];
        }
        $metadata = json_decode((string) $this->entityManager()->getConnection()->fetchOne('SELECT metadata FROM time_track_entries'), true);
        self::assertIsArray($metadata);
        self::assertSame($won, $metadata['n'] ?? null, 'every committed correction is in the row: no lost update');
        self::assertGreaterThan(0, $won);
    }

    /**
     * 1.40.0 (REQ-RUNTIME-003 rule 6): a correction waiting on the owner's lock fails with nothing committed
     * (CONFLICT_001), the connection is back at its entry level, and the retry with the same version corrects.
     */
    public function testACorrectionBehindTheOwnersLockFailsWithNothingCommittedAndTheRetryCorrects(): void
    {
        $start = (new DateTimeImmutable('today -2 days'))->setTime(9, 0);
        $entry = new TimeEntry($this->user, 'task-1', 'Task', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();
        $operations = self::getContainer()->get(TimeEntryOperationsInterface::class);
        self::assertInstanceOf(TimeEntryOperationsInterface::class, $operations);
        $query = self::getContainer()->get(TimeEntryQueryInterface::class);
        self::assertInstanceOf(TimeEntryQueryInterface::class, $query);
        $version = ($query->find($entry->getId()) ?? self::fail())->version();
        $this->shortLockWait($this->entityManager()->getConnection());

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        $blocker->executeQuery('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$this->user->getId()]);
        $failure = null;
        try {
            $operations->correct((string) $this->user->getId(), $entry->getId(), $version, new TimeEntryCorrection(durationSeconds: 60));
        } catch (TransientStorageFailure $exception) {
            $failure = $exception;
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }

        self::assertInstanceOf(TransientStorageFailure::class, $failure);
        self::assertSame('CONFLICT_001', ConflictCode::forFailure($failure)->value);
        self::assertFalse($this->entityManager()->getConnection()->isTransactionActive());
        self::assertSame(3600, (int) $this->entityManager()->getConnection()->fetchOne('SELECT duration_seconds FROM time_track_entries'), 'nothing committed');

        self::assertSame(60, $operations->correct((string) $this->user->getId(), $entry->getId(), $version, new TimeEntryCorrection(durationSeconds: 60))->after->entry->durationSeconds, 'the retry corrects');
        self::assertSame(60, (int) $this->entityManager()->getConnection()->fetchOne('SELECT duration_seconds FROM time_track_entries'));
    }

    /**
     * 1.40.0: the same as {@see self::testTwoProcessesRevokingTheSameSessionsRevokeEachOnce()} through the id-based
     * `ClientSessionRevokerInterface::revokeSession()`.
     */
    public function testTwoProcessesRevokingSessionsByIdsRevokeEachOnce(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        for ($i = 0; $i < 20; ++$i) {
            $auth->issueToken($this->user, ClientType::Desktop, 'app-password-' . $i);
        }

        $revoked = 0;
        foreach ($this->workers('revoke-session', 20, 2) as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            $revoked += $report['ok'];
        }
        self::assertSame(20, $revoked, 'every session revoked exactly once');
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * 1.40.1 (audit ZAN-1): inside a transaction the host opened and already read in (REPEATABLE READ on MySQL and
     * MariaDB keeps that snapshot), an entry another request committed afterwards still counts as an overlap, and a
     * period another request locked afterwards still refuses the correction: both checks read under a shared lock.
     */
    public function testChecksInsideAnOlderHostSnapshotSeeWhatOthersCommittedSince(): void
    {
        $this->withoutSnapshotIsolation();
        $start = (new DateTimeImmutable('today -2 days'))->setTime(9, 0);
        $entry = new TimeEntry($this->user, 'task-1', 'Task', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web);
        $other = new TimeEntry($this->user, 'task-1', 'Task', null, $start->modify('+5 hours'), $start->modify('+6 hours'), 3600, TimeEntrySource::Web);
        $entry->assignScopeKey('org-a');
        $other->assignScopeKey('org-a');
        $timesheet = TimesheetFixtures::open($this->user, 'org-a', $start->format('o-\WW'));
        foreach ([$entry, $other, $timesheet] as $row) {
            $this->entityManager()->persist($row);
        }
        $this->entityManager()->flush();
        $operations = self::getContainer()->get(TimeEntryOperationsInterface::class);
        self::assertInstanceOf(TimeEntryOperationsInterface::class, $operations);
        $query = self::getContainer()->get(TimeEntryQueryInterface::class);
        self::assertInstanceOf(TimeEntryQueryInterface::class, $query);
        $ownerId    = (string) $this->user->getId();
        $connection = $this->entityManager()->getConnection();
        $writer     = $this->otherConnection();

        // An overlap committed after the host's snapshot.
        $version = $this->versionOf($query, $entry->getId());
        $connection->beginTransaction();
        try {
            $connection->fetchAllAssociative('SELECT id, started_at, ended_at FROM time_track_entries');
            $writer->executeStatement('UPDATE time_track_entries SET started_at = ?, ended_at = ? WHERE id = ?', [$start->modify('+90 minutes')->format('Y-m-d H:i:s'), $start->modify('+150 minutes')->format('Y-m-d H:i:s'), $other->getId()]);
            try {
                $operations->correct($ownerId, $entry->getId(), $version, new TimeEntryCorrection(endedAt: $start->modify('+2 hours')));
                self::fail('the overlap committed since the snapshot was not seen');
            } catch (TimeEntryCorrectionException $refused) {
                self::assertSame(TimeEntryCorrectionException::OVERLAP, $refused->errorCode);
            }
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
        }

        // A period lock committed after the host's snapshot.
        $version = $this->versionOf($query, $entry->getId());
        $connection->beginTransaction();
        try {
            $connection->fetchAllAssociative('SELECT id, locked_at FROM time_track_timesheets');
            $writer->executeStatement('UPDATE time_track_timesheets SET locked_at = ? WHERE id = ?', [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $timesheet->getId()]);
            try {
                $operations->correct($ownerId, $entry->getId(), $version, new TimeEntryCorrection(durationSeconds: 60));
                self::fail('the period lock committed since the snapshot was not seen');
            } catch (PeriodLockedException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
            $writer->close();
        }
        self::assertSame(3600, (int) $connection->fetchOne('SELECT duration_seconds FROM time_track_entries WHERE id = ?', [$entry->getId()]));
    }

    /**
     * 2.7.1 (audits ZGC-L1, ZGC-I7): a purge in another process runs while an approval of an expired request holds the
     * request's row lock and has not committed. Whoever locks the row first wins, and either way the credential is
     * revoked exactly once: the purge waits, its `DELETE` sees the approval and keeps the row, and the next purge revokes
     * it; or (a slow worker) the purge reads the committed approval and revokes it itself. Up to 2.7.0 the purge's
     * `DELETE` waited for the lock and then deleted the approved row unrevoked (an orphan credential).
     */
    public function testAPurgeRacingAnApprovalNeverDeletesItUnrevoked(): void
    {
        $request = new DeviceAuthorization(DeviceAuthorizationService::hash('race-device'), DeviceAuthorizationService::hash('race-user'), ClientType::Desktop, 'Laptop', ['timer:read'], new DateTimeImmutable('-1 hour'), new DateTimeImmutable('-2 hours'));
        $this->entityManager()->persist($request);
        $this->entityManager()->flush();
        $revoked = [];
        $events  = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $events->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event) use (&$revoked): void {
            if ($event->reason === DeviceAuthorizationService::EXPIRED_UNCLAIMED) {
                $revoked[] = (string) $event->credentialId;
            }
        });

        // The approval: the request's row lock, then the approved state, not committed yet.
        $approval = $this->otherConnection();
        $approval->beginTransaction();
        try {
            $approval->fetchOne('SELECT id FROM time_track_device_codes WHERE id = ? FOR UPDATE', [$request->getId()]);
            $approval->executeStatement('UPDATE time_track_device_codes SET status = ?, user_id = ?, credential_id = ? WHERE id = ?', ['approved', $this->user->getId(), 'cred-race', $request->getId()]);
            $running = $this->spawn('device-purge', 1, 1);
            usleep(1_000_000); // The purge reached the request's lock.
            $approval->commit();
        } finally {
            $approval->close();
        }
        [$report] = $this->collect($running);
        self::assertSame([], $report['errors'], (string) json_encode($report));

        $connection = $this->entityManager()->getConnection();
        if ((int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_device_codes') === 1) {
            self::assertSame(0, $report['refused'][DeviceAuthorizationService::EXPIRED_UNCLAIMED] ?? 0);
            self::assertSame('approved', $connection->fetchOne('SELECT status FROM time_track_device_codes'), 'the purge kept the approved row');
            $devices = self::getContainer()->get(DeviceAuthorizationService::class);
            self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
            self::assertSame(1, $devices->purgeExpired());
            self::assertSame(['cred-race'], $revoked, 'the next purge revokes it');
        } else {
            self::assertSame(1, $report['refused'][DeviceAuthorizationService::EXPIRED_UNCLAIMED] ?? 0, 'deleted, so revoked by the worker: ' . json_encode($report));
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_device_codes'));
    }

    /**
     * 2.9.0 (device token exchange): two processes exchange the same time token at the same moment. The time token's row
     * lock serialises them and the replay claim is taken under it: one mints the `chat` token, the other answers
     * `exchange_in_progress` with nothing minted — never two live `chat` tokens, never an error.
     */
    public function testTwoProcessesExchangingOneTokenMintOnce(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-password-exchange');

        $reports = $this->workers('exchange', 1, 2);

        $ok      = 0;
        $replays = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            $ok += $report['ok'];
            $replays += $report['refused'][DeviceExchangeRefusedException::IN_PROGRESS] ?? 0;
        }
        self::assertSame([1, 1], [$ok, $replays], (string) json_encode($reports));
        $connection = $this->entityManager()->getConnection();
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"));
    }

    /**
     * 2.9.0 (REQ-RUNTIME-003 rule 6): an exchange waiting on the time token's row lock fails with nothing committed and
     * nothing minted left behind (the credential minted before the failure is never minted: the lock comes first); the
     * retry after the replay window mints.
     */
    public function testAnExchangeBehindTheTokensLockMintsNothing(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-password-exchange');
        $connection = $this->entityManager()->getConnection();
        $id         = (string) $connection->fetchOne('SELECT id FROM time_track_client_tokens');
        $token      = $this->bundleEntityManager()->find(ClientToken::class, $id);
        self::assertInstanceOf(ClientToken::class, $token);
        $exchange = self::getContainer()->get(DeviceFamilyExchangeService::class);
        self::assertInstanceOf(DeviceFamilyExchangeService::class, $exchange);
        $this->shortLockWait($this->bundleEntityManager()->getConnection());

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        $blocker->executeQuery('SELECT id FROM time_track_client_tokens WHERE id = ? FOR UPDATE', [$id]);
        $failure = null;
        try {
            $exchange->exchange($token, $this->user, ['chat'], null);
        } catch (TransientStorageFailure $exception) {
            $failure = $exception;
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }

        self::assertInstanceOf(TransientStorageFailure::class, $failure);
        self::assertSame('CONFLICT_001', ConflictCode::forFailure($failure)->value);
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"));
        self::assertTrue($this->entityManager()->isOpen(), 'the application\'s manager is left open');

        $token = $this->bundleEntityManager()->find(ClientToken::class, $id) ?? self::fail('the time token is gone');
        $exchange->exchange($token, $this->user, ['chat'], null);
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"), 'the retry mints (the failed call took no replay claim)');
    }

    /**
     * Audit ZHK-L1: another process exchanges the time token and is inside its unit (it holds the time token's row lock,
     * its host minter is slow) when the device signs out here. The sign-out's cascade locks the time token first, so it
     * waits for the exchange's commit and then sees — and deletes — the token it minted: no token of the device survives
     * (up to the fix, the cascade read the device's sessions without a lock and the minted token stayed valid).
     */
    public function testASignOutWaitsForAnExchangeInFlightAndEndsWhatItMinted(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-exchange');
        $connection = $this->entityManager()->getConnection();
        $timeId     = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'");
        $cascade    = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);

        $running = $this->spawn('exchange-slow', 1, 1);
        usleep(1_000_000); // The worker holds the lock and waits on its minter (3 s).
        $started = microtime(true);
        $ended   = $cascade->endDevice((string) $this->user->getId(), $timeId, $timeId, null, DeviceSessionCascade::REASON_LOGOUT);
        $waited  = microtime(true) - $started;
        $reports = $this->collect($running);

        self::assertSame([], $reports[0]['errors'], (string) json_encode($reports));
        self::assertSame(1, $reports[0]['ok'], 'the exchange committed its chat token');
        self::assertTrue($ended);
        self::assertGreaterThan(0.5, $waited, 'the cascade waited for the exchange\'s lock');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens'), 'the minted chat token ended with the device');
    }

    /**
     * Audit ZHP-L1 (2.10.0): the host opened a transaction and already read the client tokens (REPEATABLE READ on MySQL
     * and MariaDB keeps that snapshot). Another process then exchanges the device's time token and commits a `chat`
     * token. Revoking the time session inside the host's transaction still ends that chat token: the cascade reads the
     * device's sessions with a locking read, which sees the latest committed rows whatever the snapshot (2.9.0: a plain
     * read from the host's snapshot missed it, and the chat token stayed valid).
     */
    public function testARevocationInsideAnOlderHostSnapshotEndsWhatAnExchangeCommittedSince(): void
    {
        $this->withoutSnapshotIsolation();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-snapshot');
        $connection = $this->entityManager()->getConnection();
        $timeId     = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'");
        $observer   = $this->otherConnection();

        $connection->beginTransaction();
        try {
            $connection->fetchAllAssociative('SELECT id, scope_family FROM time_track_client_tokens'); // The host's snapshot.
            [$report] = $this->workers('exchange', 1, 1);
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(1, $report['ok'], 'the other process committed a chat token');
            self::assertSame(1, (int) $observer->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"));
            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"), 'the host\'s snapshot does not see it (the case of the audit)');
            }

            self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($timeId, $this->user));
            $connection->commit();
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
            }
        }

        self::assertSame(0, (int) $observer->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens'), 'the chat token the exchange committed ended with the device');
        $observer->close();
    }

    /**
     * Audit ZHS-1 (2.10.1): the host opened a transaction and already read the client tokens (REPEATABLE READ on MySQL
     * and MariaDB keeps that snapshot). Another process then signs in from the credential — a new `time` session — and
     * exchanges it for a `chat` token. Deleting the credential inside the host's transaction (`revokeByCredential()`)
     * still ends that chat token: the credential's sessions are found with a locking read, which sees the latest
     * committed rows whatever the snapshot (2.10.0: a plain read from the host's snapshot missed the time session, so its
     * device was never ended and the chat token stayed valid).
     */
    public function testACredentialRevocationInsideAnOlderHostSnapshotEndsADeviceSignedInSince(): void
    {
        $this->withoutSnapshotIsolation();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-kept');
        $connection = $this->entityManager()->getConnection();
        $observer   = $this->otherConnection();

        $connection->beginTransaction();
        try {
            $connection->fetchAllAssociative('SELECT id, credential_id FROM time_track_client_tokens'); // The host's snapshot.
            [$report] = $this->workers('issue-exchange', 1, 1);
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(1, $report['ok'], 'the other process signed in and committed a chat token');
            self::assertSame(1, (int) $observer->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'chat'"));
            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE credential_id = 'app-cred-late'"), 'the host\'s snapshot does not see the new time session (the case of the audit)');
            }

            self::assertSame(1, $revoker->revokeByCredential('app-cred-late', $this->user), 'the credential\'s own time token');
            $connection->commit();
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
            }
        }

        self::assertSame(['app-cred-kept'], $observer->fetchFirstColumn('SELECT credential_id FROM time_track_client_tokens'), 'the chat token of the device signed in since ended with it; the other credential\'s token kept');
        $observer->close();
    }

    /**
     * Audit ZNE-v2-I1 (2.12.1): this process plays a desktop update credential issue inside its unit (it holds the
     * session's row lock) while another process revokes the session's credential through a revoker without the device
     * cascade. The revocation locks the credential's time rows first, so it waits for the issue's commit and then
     * deletes the update credential it committed (up to 2.12.0 a single `DELETE … WHERE credential_id = ?` waited on
     * the session row and, on PostgreSQL READ COMMITTED, re-checked only the rows of its statement snapshot: the update
     * credential survived the revocation; on InnoDB it could deadlock).
     */
    public function testACredentialRevocationWaitsForAnUpdateCredentialIssueAndEndsIt(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);
        $session = $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-race')['token'];
        $auth->issueToken($this->user, ClientType::Desktop, 'app-cred-kept');
        $connection = $this->bundleEntityManager()->getConnection();
        $sessionId  = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE credential_id = 'app-cred-race'");
        $updates    = new DesktopUpdateCredentials($store, new ClientApiAuditor(), enabled: true);

        $connection->beginTransaction();
        try {
            $connection->fetchOne('SELECT id FROM time_track_client_tokens WHERE id = ? FOR UPDATE', [$sessionId]); // The issue's first lock.
            $running = $this->spawn('revoke-credential-plain', 1, 1);
            usleep(1_000_000); // The revocation reached the session's row lock and waits.
            $issued = $updates->issueFor($session, null, null);
            $connection->commit();
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the issue's transaction)
            }
        }
        $reports = $this->collect($running);

        self::assertNotNull($issued, 'the issue committed an update credential');
        self::assertSame([], $reports[0]['errors'], (string) json_encode($reports));
        self::assertSame(2, $reports[0]['ok'], 'the session and the update credential the issue committed');
        $observer = $this->otherConnection();
        self::assertSame(['app-cred-kept'], $observer->fetchFirstColumn('SELECT credential_id FROM time_track_client_tokens'), 'no token of the revoked credential survives; another credential kept');
        $observer->close();
    }

    /**
     * Audit ZHS-1 (2.10.1): the credential's locking read locks that credential's rows and leaves another credential of the
     * same owner free. The plan is printed (EXPLAIN) and the credential index is asserted on MySQL / MariaDB.
     */
    public function testTheCredentialLockLeavesOtherCredentialsFree(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        for ($i = 0; $i < 30; ++$i) {
            $auth->issueToken($this->user, ClientType::Desktop, sprintf('app-cred-%02d', $i));
        }
        $connection = $this->entityManager()->getConnection();
        $mysql      = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if ($mysql) {
            $connection->fetchAllAssociative('ANALYZE TABLE time_track_client_tokens');
        } else {
            $connection->executeStatement('ANALYZE time_track_client_tokens');
        }
        $mine  = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE credential_id = 'app-cred-03'");
        $other = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE credential_id = 'app-cred-17'");
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);
        $probe = $this->otherConnection();

        $plan = $this->explain($connection, 'SELECT id FROM time_track_client_tokens WHERE credential_id = ? ORDER BY id ASC', ['app-cred-03']);
        fwrite(STDERR, "\n[ZHS-1] EXPLAIN credential read (" . $connection->getDatabasePlatform()::class . '): ' . json_encode($plan) . "\n");
        if ($mysql) {
            self::assertSame('time_track_client_tokens_credential_idx', $plan[0]['key'] ?? null, (string) json_encode($plan));
            self::assertSame('ref', $plan[0]['type'] ?? null, (string) json_encode($plan));
        }

        $locked = $store->inTransaction(fn (): array => [$store->lockSessionsByCredentialId('app-cred-03'), $this->lockedElsewhere($probe, $mine), $this->lockedElsewhere($probe, $other)]);
        self::assertCount(1, $locked[0]);
        self::assertTrue($locked[1], 'the credential\'s own row is locked');
        self::assertFalse($locked[2], 'another credential of the owner is free');
        $probe->close();
    }

    /**
     * Audit ZHP-L1 (2.10.0): two processes end disjoint devices of one owner at the same moment (each revocation runs the
     * device cascade). The cascade's locking read takes the device's rows only, through the device index, so they never
     * deadlock (2.9.0 pre-tag: a locking read narrowed by owner only locked every token of the owner, and two cascades of
     * two devices deadlocked).
     */
    public function testTwoProcessesEndingDevicesOfOneOwnerNeverDeadlock(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        for ($i = 0; $i < 40; ++$i) {
            $device = sprintf('device-%02d', $i);
            $auth->issueFamilyToken($this->user, ClientType::Desktop, 'app-cred-' . $i, 'time', ClientScope::values(ClientScope::normalize(null)), $device);
            $auth->issueFamilyToken($this->user, ClientType::Desktop, 'chat-cred-' . $i, 'chat', ['chat:read'], $device);
        }
        $auth->issueFamilyToken($this->approver, ClientType::Desktop, 'chat-cred-other', 'chat', ['chat:read'], 'device-00');

        $reports = $this->collect($this->spawnEach(['end-devices-even', 'end-devices-odd'], 1));

        $ended = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($reports));
            self::assertSame(20, $report['ok'], (string) json_encode($reports));
            $ended += $report['ok'];
        }
        self::assertSame(40, $ended);
        $connection = $this->entityManager()->getConnection();
        self::assertSame(['chat-cred-other'], $connection->fetchFirstColumn('SELECT credential_id FROM time_track_client_tokens'), 'every device of the owner ended, another person\'s token on a same-named device kept');
    }

    /**
     * Audit ZHP-L1 (2.10.0): the cascade's locking read of one device locks that device's rows and leaves the owner's
     * other devices free. The plans are printed (EXPLAIN) and the index is asserted on MySQL / MariaDB (on PostgreSQL a
     * `FOR UPDATE` locks the rows it returns only, whatever the plan). Without the index (a host that has not run the
     * 2.10.0 schema change) the result stays the same, but on MySQL / MariaDB the other device is locked too: more
     * contention, never a wrong result.
     */
    public function testTheDeviceLockLeavesTheOwnersOtherDevicesFree(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        for ($i = 0; $i < 30; ++$i) {
            $auth->issueFamilyToken($this->user, ClientType::Desktop, 'app-cred-' . $i, 'time', ClientScope::values(ClientScope::normalize(null)), sprintf('device-%02d', $i));
            $auth->issueFamilyToken($this->user, ClientType::Desktop, 'chat-cred-' . $i, 'chat', ['chat:read'], sprintf('device-%02d', $i));
            $auth->issueFamilyToken($this->approver, ClientType::Desktop, 'chat-cred-x' . $i, 'chat', ['chat:read'], sprintf('other-%02d', $i));
        }
        $connection = $this->entityManager()->getConnection();
        $mysql      = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if ($mysql) {
            $connection->fetchAllAssociative('ANALYZE TABLE time_track_client_tokens');
        } else {
            $connection->executeStatement('ANALYZE time_track_client_tokens');
        }
        $owner = (string) $this->user->getId();
        $mine  = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE device_key = 'device-03' AND scope_family = 'chat'");
        $other = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE device_key = 'device-04' AND scope_family = 'chat'");
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);
        $probe = $this->otherConnection();

        $device = 'SELECT id FROM time_track_client_tokens WHERE device_key = ? AND user_id = ? ORDER BY id ASC';
        $plan   = $this->explain($connection, $device, ['device-03', $owner]);
        fwrite(STDERR, "\n[ZHP-L1] EXPLAIN device read (" . $connection->getDatabasePlatform()::class . '): ' . json_encode($plan) . "\n");
        fwrite(STDERR, '[ZHP-L1] EXPLAIN single OR read: ' . json_encode($this->explain($connection, 'SELECT id FROM time_track_client_tokens WHERE user_id = ? AND (device_key = ? OR id = ?) ORDER BY id ASC', [$owner, 'device-03', 'device-03'])) . "\n");
        if ($mysql) {
            self::assertSame('time_track_client_tokens_device_idx', $plan[0]['key'] ?? null, (string) json_encode($plan));
            self::assertSame('ref', $plan[0]['type'] ?? null, (string) json_encode($plan));
        }

        $locked = $store->inTransaction(fn (): array => [$store->lockDeviceSessions($owner, 'device-03'), $this->lockedElsewhere($probe, $mine), $this->lockedElsewhere($probe, $other)]);
        self::assertCount(2, $locked[0]);
        self::assertTrue($locked[1], 'the device\'s own rows are locked');
        self::assertFalse($locked[2], 'the owner\'s other device is free');

        DeviceIndexSchemaTest::runScripts($connection, 'down');
        $plan = $this->explain($connection, $device, ['device-03', $owner]);
        fwrite(STDERR, '[ZHP-L1] EXPLAIN device read without the index: ' . json_encode($plan) . "\n");
        $locked = $store->inTransaction(fn (): array => [$store->lockDeviceSessions($owner, 'device-03'), $this->lockedElsewhere($probe, $other)]);
        self::assertCount(2, $locked[0], 'the same result without the index');
        if ($mysql) {
            self::assertTrue($locked[1], 'without the index InnoDB locks more than the device (contention only)');
        }
        $probe->close();
    }

    /**
     * 2.9.0 (TT-VOID-IMPORTED): two processes void every imported entry of one source in batches at the same moment. Rows
     * are locked in id order and read again under the lock: each entry is voided exactly once (one revision each), the
     * other process counts it as already voided; no error, nothing detached.
     */
    public function testTwoProcessesVoidingTheSameImportedEntriesVoidEachOnce(): void
    {
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(TimeEntryRepositoryInterface::class, $repository);
        $writer = new ImportedTimeEntryWriter($repository, keepVoided: true);
        $start  = new DateTimeImmutable('2026-01-05 08:00:00');
        $rows   = [];
        for ($i = 0; $i < 30; ++$i) {
            $at     = $start->modify('+' . $i . ' hours');
            $rows[] = [$this->user, new ImportedTimeEntryData('clickup:race', 'r-' . $i, 'task-1', 'Task', null, $at, $at->modify('+30 minutes'), 1800)];
        }
        $writer->upsertMany($rows);

        $reports = $this->workers('void-imported', 1, 2);

        $voided = 0;
        foreach ($reports as $report) {
            self::assertSame([], $report['errors'], (string) json_encode($report));
            self::assertSame(0, $report['detached']);
            $voided += $report['ok'];
        }
        self::assertSame(30, $voided, 'every entry voided exactly once: ' . json_encode($reports));
        $connection = $this->entityManager()->getConnection();
        self::assertSame(30, (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_entries WHERE voided_at IS NOT NULL'));
        self::assertSame(30, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_entry_revisions WHERE kind = 'voided'"), 'one revision per entry');
    }

    private function versionOf(TimeEntryQueryInterface $query, string $entryId): string
    {
        return ($query->find($entryId) ?? self::fail('no entry ' . $entryId))->version();
    }

    /**
     * Runs `$processes` workers of the action at the same moment.
     *
     * @return list<array{ok: int, refused: array<string, int>, errors: array<string, int>, detached: int}>
     */
    private function workers(string $action, int $count, int $processes): array
    {
        return $this->collect($this->spawn($action, $count, $processes));
    }

    /**
     * Starts `$processes` workers of the action and gives them the start signal once every one booted its kernel.
     *
     * @return list<array{0: resource, 1: array<int, resource>}>
     */
    private function spawn(string $action, int $count, int $processes): array
    {
        return $this->spawnEach($processes > 0 ? array_fill(0, $processes, $action) : [], $count);
    }

    /**
     * Since 2.10.0: starts one worker per action (each with its own action) and gives them the start signal at once.
     *
     * @param list<string> $actions
     *
     * @return list<array{0: resource, 1: array<int, resource>}>
     */
    private function spawnEach(array $actions, int $count): array
    {
        $running = [];
        foreach ($actions as $action) {
            $pipes = [];
            // @phpstan-ignore-next-line (a test helper: the workers end after their loop, and the CI step has a timeout)
            $process = proc_open([PHP_BINARY, __DIR__ . '/worker.php', $action, (string) $count, (string) $this->user->getId(), (string) $this->approver->getId()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['TIME_TRACK_TEST_DATABASE_URL' => FunctionalKernel::databaseUrl()] + getenv());
            self::assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        usleep(1_500_000); // Every worker booted its kernel.
        foreach ($running as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }

        return $running;
    }

    /**
     * Waits for the workers and reads their reports.
     *
     * @param list<array{0: resource, 1: array<int, resource>}> $running
     *
     * @return list<array{ok: int, refused: array<string, int>, errors: array<string, int>, detached: int}>
     */
    private function collect(array $running): array
    {
        $reports = [];
        foreach ($running as [$process, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($process);
            /** @var array{ok: int, refused: array<string, int>, errors: array<string, int>, detached: int}|null $report */
            $report = json_decode($out !== '' ? $out : 'null', true);
            self::assertIsArray($report, 'worker output: ' . $out . $err);
            $reports[] = $report;
        }

        return $reports;
    }

    /**
     * Whether the row is locked by another transaction (`FOR UPDATE NOWAIT` from another connection fails).
     */
    private function lockedElsewhere(Connection $probe, string $id): bool
    {
        $probe->beginTransaction();
        try {
            $probe->fetchOne('SELECT id FROM time_track_client_tokens WHERE id = ? FOR UPDATE NOWAIT', [$id]);

            return false;
        } catch (DbalException) {
            return true;
        } finally {
            $probe->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
        }
    }

    /**
     * The plan of a statement (MySQL / MariaDB: the EXPLAIN rows; PostgreSQL: the plan lines, sequential scans off so the
     * plan shows whether an index can serve it on a small table).
     *
     * @param list<string> $params
     *
     * @return list<array<string, mixed>>
     */
    private function explain(Connection $connection, string $sql, array $params): array
    {
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeStatement('SET enable_seqscan = off');
            try {
                return $connection->fetchAllAssociative('EXPLAIN ' . $sql, $params);
            } finally {
                $connection->executeStatement('SET enable_seqscan = on');
            }
        }

        return $connection->fetchAllAssociative('EXPLAIN ' . $sql, $params);
    }

    /**
     * Since 2.12.1 (audit ZNJ-L1, MariaDB 11.8 in CI): the "older host snapshot" tests play a host transaction that keeps
     * a read view across other requests' commits. On MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` (the 11.8
     * default) such a transaction fails closed with error 1020 instead (`TransientStorageFailure`: retry the whole
     * transaction; documented as ZHT-1 (b)), so these tests turn it off for the test's own connections.
     */
    private function withoutSnapshotIsolation(): void
    {
        foreach ([$this->entityManager()->getConnection(), $this->bundleEntityManager()->getConnection()] as $connection) {
            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform && $connection->fetchAllAssociative("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== []) {
                $connection->executeStatement('SET SESSION innodb_snapshot_isolation = OFF');
            }
        }
    }

    private function otherConnection(): Connection
    {
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse(FunctionalKernel::databaseUrl());

        return DriverManager::getConnection($params);
    }

    private function shortLockWait(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement("SET lock_timeout = '1s'");
        }
    }
}
