<?php

declare(strict_types=1);

/*
 * 1.27.0 (Beacon spec 239): one worker process of the load-readiness database tests. It boots the functional test
 * kernel on TIME_TRACK_TEST_DATABASE_URL (the schema is created by the test), waits for the start signal (a line on
 * STDIN) so every worker runs at the same moment, runs one action N times and prints a JSON report:
 * {"ok": n, "refused": {code: n}, "errors": {class: n}, "detached": n}.
 *
 * Usage: php tests/Database/worker.php <action> <count> <ownerId> [<approverId>]
 * Actions: `ledger`, `start`, `revoke` (1.34.0: revoke every stored client session by its id, as the owner),
 * `start-without-task` (1.36.0: start a timer without a task and keep it; only one may ever run), `correct` (1.40.0:
 * read the only entry by id and add 1 to its metadata counter `n` through `TimeEntryOperationsInterface::correct()` with
 * the version read), `revoke-session` (1.40.0: `revoke` through `ClientSessionRevokerInterface::revokeSession()` by id),
 * `device-purge` (2.7.1, audit ZGC-L1: `DeviceAuthorizationService::purgeExpired()`; the credentials it revoked are counted
 * in `refused.device_code_expired`), `exchange` (2.9.0: the device token exchange of the only `time` token for `chat`;
 * refusals counted by their error), `void-imported` (2.9.0: the bulk void of every imported entry of `clickup:race`, batch
 * by batch; `ok` = entries this process voided, `refused.skipped` = entries it found voided already, `refused.transient`
 * = batches retried after a transient failure; the host grants the bulk access check, audit ZHK-L3), `exchange-slow`
 * (audit ZHK-L1: `exchange` with a host minter that holds each mint 3 s inside the exchange's unit), `end-devices-even` /
 * `end-devices-odd` (2.10.0, audit ZHP-L1: revoke the time session of every other device of the owner by id — the time
 * tokens in id order, those at even or odd positions — so two processes end disjoint devices of one owner at once; each
 * revocation runs the device cascade; `ok` = devices ended, `refused.not_found` = time sessions gone already),
 * `issue-exchange` (2.10.1, audit ZHS-1: sign in from the credential `app-cred-late` — a new `time` session — and exchange
 * it for `chat`; `ok` = exchanges done), `revoke-credential-plain` (2.12.1, audit ZNE-v2-I1: `revokeByCredential()` of
 * `app-cred-race` through a token revoker without the device cascade; `ok` = tokens deleted).
 */

use Doctrine\ORM\EntityManagerInterface;
use Nowo\TimeTrackBundle\Client\ClientSessionRevokerInterface;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackEntityManager;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\LedgerKind;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\ImportedTimeEntriesVoidAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\ActiveTimerConflictException;
use Nowo\TimeTrackBundle\Exception\DeviceExchangeRefusedException;
use Nowo\TimeTrackBundle\Exception\LedgerRefusedException;
use Nowo\TimeTrackBundle\Exception\TimeEntryCorrectionException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryCriteria;
use Nowo\TimeTrackBundle\Query\TimeEntryQueryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedWorkingCalendar;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\WorkingTime\BalanceLedger;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $action, $count, $ownerId] = $argv + [null, '', '0', ''];
$approverId                   = $argv[4] ?? '';

$kernel = new FunctionalKernel([
    'timesheets'   => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class],
    'working_time' => ['enabled' => true, 'calendar_provider' => FixedWorkingCalendar::class],
    'entries'      => ['allow_without_task' => true],
    // Since 2.9.0: the device token exchange (a `chat` family, a family-aware minter) and voidable imports.
    'client_api' => [
        'device_flow'       => ['enabled' => true, 'exchange' => ['enabled' => true], 'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]]],
        'credential_issuer' => RecordingFamilyCredentialMinter::class,
    ],
    'imports' => ['voidable' => true],
], debug: false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if (!$container instanceof ContainerInterface) {
    throw new LogicException('The functional kernel has no test container.');
}
$em        = $container->get('doctrine.orm.entity_manager');
$scopes    = $container->get(FixedScopeProvider::class);
$approvers = $container->get(StubTimesheetApproverProvider::class);
$ledger    = $container->get(BalanceLedger::class);
$timers    = $container->get(TimerService::class);
$revoker   = $container->get(ClientTokenRevoker::class);
$sessions2 = $container->get(ClientSessionRevokerInterface::class);
$entryOps  = $container->get(TimeEntryOperationsInterface::class);
$query     = $container->get(TimeEntryQueryInterface::class);
$devices   = $container->get(DeviceAuthorizationService::class);
$events    = $container->get('event_dispatcher');
$exchange  = $container->get(DeviceFamilyExchangeService::class);
$bulkVoid  = $container->get(ImportedTimeEntryVoidService::class);
$bundleEm  = $container->get(TimeTrackEntityManager::class);
$auth      = $container->get(ClientAuthService::class);
if (!$exchange instanceof DeviceFamilyExchangeService || !$bulkVoid instanceof ImportedTimeEntryVoidService || !$bundleEm instanceof EntityManagerInterface || !$auth instanceof ClientAuthService) {
    throw new LogicException('The functional kernel lacks a 2.9.0 service of the worker.');
}
if (!$em instanceof EntityManagerInterface || !$scopes instanceof FixedScopeProvider || !$approvers instanceof StubTimesheetApproverProvider || !$ledger instanceof BalanceLedger || !$timers instanceof TimerService || !$revoker instanceof ClientTokenRevoker || !$sessions2 instanceof ClientSessionRevokerInterface || !$entryOps instanceof TimeEntryOperationsInterface || !$query instanceof TimeEntryQueryInterface || !$devices instanceof DeviceAuthorizationService || !$events instanceof EventDispatcherInterface) {
    throw new LogicException('The functional kernel lacks a service of the worker.');
}
$owner    = $em->find(AppUser::class, (int) $ownerId);
$approver = $approverId === '' ? null : $em->find(AppUser::class, (int) $approverId);
if (!$owner instanceof AppUser || !$approver instanceof AppUser) {
    throw new LogicException('Unknown owner or approver.');
}
$scopes->memberships  = [$ownerId => ['org-a'], $approverId => ['org-a']];
$approvers->approvers = ['org-a' => [$approverId => [$ownerId]]];

$report = ['ok' => 0, 'refused' => [], 'errors' => [], 'detached' => 0];
$events->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event) use (&$report): void {
    if ($event->action === ClientApiAuditAction::DeviceDenied && $event->reason === DeviceAuthorizationService::EXPIRED_UNCLAIMED) {
        $report['refused'][DeviceAuthorizationService::EXPIRED_UNCLAIMED] = ($report['refused'][DeviceAuthorizationService::EXPIRED_UNCLAIMED] ?? 0) + 1;
    }
});
// Since 2.9.0 (audit ZHK-L3): the host grants the bulk void of imported entries.
$events->addListener(TimeTrackEvents::IMPORTED_TIME_ENTRIES_VOID_ACCESS_CHECK, static function (ImportedTimeEntriesVoidAccessCheckEvent $event): void {
    $event->grant();
});
if ($action === 'exchange-slow') {
    $minter = $container->get(RecordingFamilyCredentialMinter::class);
    if (!$minter instanceof RecordingFamilyCredentialMinter) {
        throw new LogicException('The functional kernel lacks the recording minter.');
    }
    $minter->delayMicroseconds = 3_000_000;
}
fgets(\STDIN); // The start signal.
// 1.34.0 `revoke`: every process revokes the same sessions (ids read once, before the loop), in the same order.
$sessions = $action === 'revoke' || $action === 'revoke-session' ? array_map(strval(...), $em->getConnection()->fetchFirstColumn('SELECT id FROM time_track_client_tokens ORDER BY id')) : [];
// 2.10.0 `end-devices-*`: the owner's time sessions (ids read once), every other one by position.
$devicesToEnd = [];
if ($action === 'end-devices-even' || $action === 'end-devices-odd') {
    foreach ($em->getConnection()->fetchFirstColumn("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time' ORDER BY id") as $position => $id) {
        if ($position % 2 === ($action === 'end-devices-odd' ? 1 : 0)) {
            $devicesToEnd[] = (string) $id;
        }
    }
}
$entryId = $action === 'correct' ? (string) $em->getConnection()->fetchOne('SELECT id FROM time_track_entries') : '';
for ($i = 0; $i < (int) $count; ++$i) {
    try {
        if ($action === 'correct') {
            // Read, then write with the version read: another process may have written in between (`conflict`).
            $record = $query->find($entryId) ?? throw new LogicException('The entry is gone.');
            $n      = $record->metadata['n'] ?? 0;
            try {
                $entryOps->correct($ownerId, $entryId, $record->version(), new TimeEntryCorrection(metadata: ['n' => (is_int($n) ? $n : 0) + 1]));
                ++$report['ok'];
            } catch (TimeEntryCorrectionException $refused) {
                $report['refused'][$refused->errorCode] = ($report['refused'][$refused->errorCode] ?? 0) + 1;
            } catch (TransientStorageFailure) {
                $report['refused']['transient'] = ($report['refused']['transient'] ?? 0) + 1;
            }
            $report['detached'] += $em->contains($owner) ? 0 : 1;

            continue;
        }
        if ($action === 'exchange' || $action === 'exchange-slow') {
            $token = $bundleEm->find(ClientToken::class, (string) $em->getConnection()->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'"));
            try {
                $exchange->exchange($token instanceof ClientToken ? $token : throw new LogicException('No time token.'), $owner, ['chat'], null);
                ++$report['ok'];
            } catch (DeviceExchangeRefusedException $refused) {
                $report['refused'][$refused->error] = ($report['refused'][$refused->error] ?? 0) + 1;
            }

            continue;
        }
        if ($action === 'issue-exchange') {
            // 2.10.1 (audit ZHS-1): a time session issued after the test's host snapshot, then its device's chat token.
            $auth->issueToken($owner, ClientType::Desktop, 'app-cred-late');
            $token = $bundleEm->find(ClientToken::class, (string) $em->getConnection()->fetchOne("SELECT id FROM time_track_client_tokens WHERE credential_id = 'app-cred-late'"));
            $exchange->exchange($token instanceof ClientToken ? $token : throw new LogicException('No late time token.'), $owner, ['chat'], null);
            ++$report['ok'];

            continue;
        }
        if ($action === 'revoke-credential-plain') {
            // 2.12.1 (audit ZNE-v2-I1): the revoker as wired without the device token exchange (no device cascade).
            $store = $container->get(DoctrineOrmClientTokenRepository::class);
            $report['ok'] += (new ClientTokenRevoker($store instanceof DoctrineOrmClientTokenRepository ? $store : throw new LogicException('No Doctrine token store.')))->revokeByCredential('app-cred-race', $owner);

            continue;
        }
        if ($action === 'end-devices-even' || $action === 'end-devices-odd') {
            foreach ($devicesToEnd as $timeId) {
                if ($revoker->revokeById($timeId, $owner)->isRevoked()) {
                    ++$report['ok'];
                } else {
                    $report['refused']['not_found'] = ($report['refused']['not_found'] ?? 0) + 1;
                }
            }

            continue;
        }
        if ($action === 'void-imported') {
            $cursor = null;
            while (($report['refused']['transient'] ?? 0) < 50) {
                try {
                    $batch = $bulkVoid->voidImported($owner, new ImportedTimeEntryCriteria('clickup:race'), 'race', 10, $cursor);
                } catch (TransientStorageFailure) {
                    $report['refused']['transient'] = ($report['refused']['transient'] ?? 0) + 1;

                    continue; // The same cursor again: nothing of the batch was written.
                }
                $report['ok'] += $batch->changed;
                $report['refused']['skipped'] = ($report['refused']['skipped'] ?? 0) + $batch->skipped;
                $cursor                       = $batch->nextCursor;
                if ($cursor === null) {
                    break;
                }
            }
            $report['detached'] += $em->contains($owner) ? 0 : 1;

            continue;
        }
        if ($action === 'device-purge') {
            $report['ok'] += $devices->purgeExpired();

            continue;
        }
        if ($action === 'revoke-session') {
            if ($sessions2->revokeSession($sessions[$i] ?? '', $ownerId)->isRevoked()) {
                ++$report['ok'];
            } else {
                $report['refused']['not_found'] = ($report['refused']['not_found'] ?? 0) + 1;
            }

            continue;
        }
        if ($action === 'revoke') {
            if ($revoker->revokeById($sessions[$i] ?? '', $owner)->isRevoked()) {
                ++$report['ok'];
            } else {
                $report['refused']['not_found'] = ($report['refused']['not_found'] ?? 0) + 1;
            }
            $report['detached'] += $em->contains($owner) ? 0 : 1;

            continue;
        }
        if ($action === 'start-without-task') {
            try {
                $timers->start($owner, null, ClientType::Desktop, [], 'worker ' . getmypid(), 'org-a');
            } catch (ActiveTimerConflictException) {
                $report['refused']['running'] = ($report['refused']['running'] ?? 0) + 1;
                $report['detached'] += $em->contains($owner) ? 0 : 1;

                continue;
            }
            ++$report['ok'];

            continue;
        }
        if ($action === 'ledger') {
            $ledger->add($approver, $owner, 'org-a', LedgerKind::Adjustment, 60, '2026-10-01', 'worker ' . getmypid() . ' line ' . $i);
        } elseif ($action === 'start') {
            try {
                $timers->start($owner, 'task-1', ClientType::Desktop);
            } catch (ActiveTimerConflictException) {
                $report['refused']['running'] = ($report['refused']['running'] ?? 0) + 1;
                // Up to 1.26 a lost start reset the application's manager: its user was detached.
                $report['detached'] += $em->contains($owner) ? 0 : 1;
            }
            $timers->stop($owner);
        }
        ++$report['ok'];
    } catch (LedgerRefusedException $refused) {
        $report['refused'][$refused->getMessage()] = ($report['refused'][$refused->getMessage()] ?? 0) + 1;
    } catch (Throwable $error) {
        $report['errors'][$error::class] = ($report['errors'][$error::class] ?? 0) + 1;
        if (!$em->isOpen()) {
            break; // A closed manager would fail every later call of this process.
        }
    }
}

echo json_encode($report, \JSON_THROW_ON_ERROR), "\n";
