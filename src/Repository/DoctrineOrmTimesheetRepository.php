<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use DateTimeImmutable;
use Doctrine\Common\Collections\Order as SortDirection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\TimeTrackBundle\Doctrine\RecoveringFlusher;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackRows;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackSavepoint;
use Nowo\TimeTrackBundle\Entity\BalanceLedgerLine;
use Nowo\TimeTrackBundle\Entity\Timesheet;
use Nowo\TimeTrackBundle\Entity\TimesheetEvent;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Enum\TimesheetStatus;
use Nowo\TimeTrackBundle\Timesheet\Period;
use Nowo\TimeTrackBundle\Timesheet\ScopeKeys;
use Nowo\TimeTrackBundle\Transaction\TimeTrackTransactionRunner;
use Nowo\TimeTrackBundle\UserRef\ExactUserIds;

use function array_chunk;
use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function implode;
use function max;
use function spl_object_id;
use function usort;

/**
 * Since 1.13: Doctrine ORM timesheet store (timesheets, plus the retention purge and the verify listing).
 */
final readonly class DoctrineOrmTimesheetRepository implements TimesheetRepositoryInterface, TimesheetRetentionRepositoryInterface, FormerOwnerTimesheetRepositoryInterface, LockingGuardTimesheetRepositoryInterface, SharedLockGuardTimesheetRepositoryInterface, ScopeGuardTimesheetRepositoryInterface
{
    /** Ids bound per `IN (...)` of the purge. */
    public const IDS_PER_QUERY = 1000;

    /** Since 1.24.1: rows read per round while a lookup keeps reading until it finds its exact match. */
    private const EXACT_PAGE = 50;

    /**
     * Receives the entity manager, its registry and (since 1.27.0) the bundle's transaction runner.
     */
    // @phpstan-ignore constructor.unusedParameter
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?ManagerRegistry $managerRegistry = null,
        private ?TimeTrackTransactionRunner $runner = null,
        ?object $hostFlushProbe = null,
    ) {
    }

    /**
     * Since 1.27.0: the bundle's transaction runner of this store.
     */
    public function runner(): TimeTrackTransactionRunner
    {
        return $this->runner ?? new TimeTrackTransactionRunner($this->entityManager, $this->managerRegistry);
    }

    /**
     * Since 1.27.0 (Beacon spec 239): the timesheet row locked (`SELECT … FOR UPDATE`) and read again inside the
     * caller's transaction (a managed instance is refreshed in place: status, hashes and version as committed); null
     * when it is gone.
     */
    public function lockForTransition(string $id): ?Timesheet
    {
        /** @var Timesheet|null $timesheet */
        $timesheet = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $timesheet instanceof Timesheet && $timesheet->getId() === $id ? $timesheet : null;
    }

    /**
     * Persists and flushes a timesheet.
     *
     * Since 1.27.0 (Beacon spec 239) a new timesheet is written through DBAL (in a savepoint inside a transaction) and
     * then managed, so a concurrent first view that created the period's row first makes this throw the unique
     * violation with the entity manager still open (up to 1.26 the failed flush closed it, and the bundle reset it, the
     * application's manager by default, in the middle of the request).
     *
     * @throws UniqueConstraintViolationException when the period's row exists already (a concurrent request created it)
     */
    public function save(Timesheet $timesheet): void
    {
        if ($this->entityManager->contains($timesheet)) {
            RecoveringFlusher::flush($this->entityManager, $this->managerRegistry);

            return;
        }
        $lost = TimeTrackRows::insert($this->entityManager, $timesheet, true);
        if ($lost instanceof UniqueConstraintViolationException) {
            throw $lost;
        }
    }

    /**
     * Runs the operation in one transaction, flushed at the end. Since 1.27.0 a unit of work of the bundle's runner
     * ({@see TimeTrackTransactionRunner::run()}): one attempt, a deadlock or lock wait timeout surfaces as
     * `TransientStorageFailure`, the connection is left at its entry level, and the application's manager is never
     * reset (up to 1.26 `wrapInTransaction()` closed it, and the bundle then reset it in the middle of the request).
     */
    public function transactional(callable $operation): mixed
    {
        return $this->runner()->run($operation);
    }

    /**
     * The timesheet with this id.
     */
    public function find(string $id): ?Timesheet
    {
        return $this->entityManager->find(Timesheet::class, $id);
    }

    /**
     * The timesheet of an owner, scope and period. Since 1.24.1 (REQ-SEC-006) the scope is re-checked byte for byte on
     * every row the query returned (no `LIMIT` before that check: on a still-folding column a look-alike scope's row
     * never hides the right one).
     */
    public function findForPeriod(string $ownerId, string $scopeKey, TimesheetPeriodKind $kind, string $periodStart): ?Timesheet
    {
        /** @var list<Timesheet> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('IDENTITY(t.user) = :owner')
            ->andWhere('t.scopeKey = :scope')
            ->andWhere('t.periodKind = :kind')
            ->andWhere('t.periodStart = :start')
            ->setParameter('owner', $ownerId)
            ->setParameter('scope', $scopeKey)
            ->setParameter('kind', $kind->value)
            ->setParameter('start', Period::date($periodStart), Types::DATE_IMMUTABLE)
            ->orderBy('t.id', SortDirection::Ascending->value)
            ->getQuery()
            ->getResult();

        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->inScope($rows, $scopeKey), [$ownerId])[0] ?? null;
    }

    /**
     * Locked or submitted timesheets of the owner overlapping the dates (one scope or all).
     */
    public function findGuarding(string $ownerId, ?string $scopeKey, string $fromDate, string $toDate): array
    {
        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->guarding('IDENTITY(t.user) = :owner', $ownerId, $scopeKey, $fromDate, $toDate), [$ownerId]);
    }

    /**
     * Since 1.15: the same by `owner_ref`, which outlives the account.
     */
    public function findGuardingByOwnerRef(string $ownerRef, ?string $scopeKey, string $fromDate, string $toDate): array
    {
        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->guarding('t.ownerRef = :owner', $ownerRef, $scopeKey, $fromDate, $toDate), [$ownerRef], static fn (Timesheet $timesheet): string => $timesheet->getOwnerRef());
    }

    /**
     * Since 1.16: the same by `owner_ref` under a shared lock, inside the caller's transaction. Since 1.16.1 a managed timesheet is not
     * refreshed, so a pending change on it survives: the guard needs only that the database returned the row, and its period, which
     * never changes.
     */
    public function findGuardingForMove(string $ownerRef, ?string $scopeKey, string $fromDate, string $toDate): array
    {
        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->guarding('t.ownerRef = :owner', $ownerRef, $scopeKey, $fromDate, $toDate, LockMode::PESSIMISTIC_READ), [$ownerRef], static fn (Timesheet $timesheet): string => $timesheet->getOwnerRef());
    }

    /**
     * Since 2.8.0 (audit ZGZ-L1): the locked or submitted timesheets of anybody in the scope overlapping the dates (index
     * `idx_time_track_timesheets_queue`: scope key first), exact key compared in PHP.
     */
    public function findGuardingInScope(string $scopeKey, string $fromDate, string $toDate): array
    {
        /** @var list<Timesheet> $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('t.scopeKey = :scope')
            ->andWhere('t.periodStart <= :to')
            ->andWhere('t.periodEnd >= :from')
            ->andWhere('t.lockedAt IS NOT NULL OR t.status = :submitted')
            ->setParameter('scope', $scopeKey)
            ->setParameter('from', Period::date($fromDate), Types::DATE_IMMUTABLE)
            ->setParameter('to', Period::date($toDate), Types::DATE_IMMUTABLE)
            ->setParameter('submitted', TimesheetStatus::Submitted->value)
            ->orderBy('t.periodStart', SortDirection::Ascending->value)
            ->getQuery()
            ->getResult();

        return $this->inScope($result, $scopeKey);
    }

    /**
     * Since 1.40.1 (audit ZAN-1): {@see self::findGuarding()} under a shared lock when a transaction is open, refreshed.
     */
    public function findGuardingShared(string $ownerId, ?string $scopeKey, string $fromDate, string $toDate): array
    {
        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->guarding('IDENTITY(t.user) = :owner', $ownerId, $scopeKey, $fromDate, $toDate, $this->entityManager->getConnection()->isTransactionActive() ? LockMode::PESSIMISTIC_READ : null, true), [$ownerId]);
    }

    /**
     * @param int|LockMode|null $lock The lock mode (an `int` constant with doctrine/dbal 3, an enum with 4; null = none)
     * @param bool $refresh Whether rows this manager already holds are refreshed from the database
     *
     * @return list<Timesheet>
     */
    private function guarding(string $ownerCondition, string $owner, ?string $scopeKey, string $fromDate, string $toDate, LockMode|int|null $lock = null, bool $refresh = false): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where($ownerCondition)
            ->andWhere('t.periodEnd >= :from')
            ->andWhere('t.periodStart <= :to')
            ->andWhere('t.lockedAt IS NOT NULL OR t.status = :submitted')
            ->setParameter('owner', $owner)
            ->setParameter('from', Period::date($fromDate), Types::DATE_IMMUTABLE)
            ->setParameter('to', Period::date($toDate), Types::DATE_IMMUTABLE)
            ->setParameter('submitted', TimesheetStatus::Submitted->value)
            ->orderBy('t.periodStart', SortDirection::Ascending->value);
        if ($scopeKey !== null) {
            $query->andWhere('t.scopeKey = :scope')->setParameter('scope', $scopeKey);
        }

        $built = $query->getQuery();
        if ($refresh) {
            $built->setHint(Query::HINT_REFRESH, true);
        }
        /** @var list<Timesheet> $result */
        $result = ($lock !== null ? $built->setLockMode($lock) : $built)->getResult();

        return $scopeKey === null ? $result : $this->inScope($result, $scopeKey);
    }

    /**
     * Timesheets of the owner in a scope overlapping the dates, oldest first.
     */
    public function findByOwner(string $ownerId, string $scopeKey, string $fromDate, string $toDate): array
    {
        /** @var list<Timesheet> $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('IDENTITY(t.user) = :owner')
            ->andWhere('t.scopeKey = :scope')
            ->andWhere('t.periodEnd >= :from')
            ->andWhere('t.periodStart <= :to')
            ->setParameter('owner', $ownerId)
            ->setParameter('scope', $scopeKey)
            ->setParameter('from', Period::date($fromDate), Types::DATE_IMMUTABLE)
            ->setParameter('to', Period::date($toDate), Types::DATE_IMMUTABLE)
            ->orderBy('t.periodStart', SortDirection::Ascending->value)
            ->getQuery()
            ->getResult();

        return ExactUserIds::keep($this->entityManager, Timesheet::class, $this->inScope($result, $scopeKey), [$ownerId]);
    }

    /**
     * Approval queue of the owners in the scope. Since 1.24.1 (REQ-SEC-006, audit OA-R2 / F4) the scope is re-checked
     * byte for byte too, and the page is filled after both checks: it reads on until it has `$limit` timesheets or no row
     * is left, so the approver of `acme` never sees `Acme`'s timesheets and a look-alike never shortens the queue.
     */
    public function findQueue(string $scopeKey, array $ownerIds, ?TimesheetStatus $status, int $limit): array
    {
        if ($ownerIds === []) {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('t.scopeKey = :scope')
            ->andWhere('IDENTITY(t.user) IN (:owners)')
            ->setParameter('scope', $scopeKey)
            ->setParameter('owners', $ownerIds)
            ->orderBy('t.periodStart', SortDirection::Ascending->value)
            ->addOrderBy('t.id', SortDirection::Ascending->value);
        if ($status instanceof TimesheetStatus) {
            $query->andWhere('t.status = :status')->setParameter('status', $status->value);
        }

        $limit  = max(1, $limit);
        $kept   = [];
        $offset = 0;
        do {
            /** @var list<Timesheet> $rows */
            $rows = $query->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();
            $offset += $limit;
            foreach (ExactUserIds::keep($this->entityManager, Timesheet::class, $this->inScope($rows, $scopeKey), $ownerIds) as $timesheet) {
                $kept[] = $timesheet;
                if (count($kept) === $limit) {
                    return $kept;
                }
            }
        } while (count($rows) === $limit);

        return $kept;
    }

    /**
     * The latest locked timesheet of the owner and scope ending before the date. Since 1.24.1 (REQ-SEC-006) the owner and
     * the scope are checked byte for byte before the first match is taken (a look-alike's newer row never hides it).
     */
    public function findLatestLockedBefore(string $ownerId, string $scopeKey, string $beforeDate): ?Timesheet
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->where('IDENTITY(t.user) = :owner')
            ->andWhere('t.scopeKey = :scope')
            ->andWhere('t.lockedAt IS NOT NULL')
            ->andWhere('t.periodEnd < :before')
            ->setParameter('owner', $ownerId)
            ->setParameter('scope', $scopeKey)
            ->setParameter('before', Period::date($beforeDate), Types::DATE_IMMUTABLE)
            ->orderBy('t.periodEnd', SortDirection::Descending->value)
            ->addOrderBy('t.id', SortDirection::Descending->value);
        $offset = 0;
        do {
            /** @var list<Timesheet> $rows */
            $rows = $query->setFirstResult($offset)->setMaxResults(self::EXACT_PAGE)->getQuery()->getResult();
            $offset += self::EXACT_PAGE;
            $exact = ExactUserIds::keep($this->entityManager, Timesheet::class, $this->inScope($rows, $scopeKey), [$ownerId]);
            if ($exact !== []) {
                return $exact[0];
            }
        } while (count($rows) === self::EXACT_PAGE);

        return null;
    }

    /**
     * Since 1.24.1 (REQ-SEC-006): the timesheets whose scope key is the key byte for byte.
     *
     * @param list<Timesheet> $rows
     *
     * @return list<Timesheet>
     */
    private function inScope(array $rows, string $scopeKey): array
    {
        return ScopeKeys::keep($rows, $scopeKey, static fn (Timesheet $timesheet): string => $timesheet->getScopeKey());
    }

    /**
     * Retention purge (since the GB fixes): first, per ledger chain, the longest **prefix** (chain order) of lines
     * effective before the date; the first line kept is marked `purged_before` so `verify` knows the chain restarts there
     * (a line in the middle of a chain is never deleted, so the chain stays verifiable). Then up to `$batchSize`
     * timesheets ended before the date with their audit rows, except those a kept ledger line still points to (they go
     * with that line: the timesheet id is part of the line's hash).
     *
     * Since 1.22.1 (audit NL): the statements run in a DBAL transaction on the manager's connection (a savepoint when the
     * host already has one open), never through `wrapInTransaction()` (which flushes the manager, the host's by default)
     * and without `clear()` (which detached every host entity and dropped its pending changes). Only the managed
     * timesheets, audit rows and ledger lines this purge deleted or marked are detached afterwards, so a later `find()`
     * reads the database. Inside a host transaction the purge is a savepoint only on DBAL 4 (or DBAL 3 with savepoints
     * enabled); otherwise a failure marks the caller's transaction rollback-only.
     */
    public function purgeBefore(string $beforeDate, int $batchSize = 500): array
    {
        $before    = Period::date($beforeDate);
        $ledgerIds = [];
        $ids       = [];
        // Since 1.27.0 one unit of work of the bundle's runner (the connection is left at its entry level after a failure).
        // @igor-ignore - Closure passed to this call only and dropped after it (no state kept).
        [$ledger, $events] = $this->runner()->runStatements(function () use ($before, $batchSize, &$ledgerIds, &$ids): array {
            $ledgerIds = [];
            $ledger    = $this->purgeLedgerPrefixes($before, $ledgerIds);

            /** @var list<array{id: string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('t.id AS id')
                ->from(Timesheet::class, 't')
                ->where('t.periodEnd < :before')
                ->andWhere('NOT EXISTS (SELECT k.id FROM ' . BalanceLedgerLine::class . ' k WHERE k.timesheet = t)')
                ->setParameter('before', $before, Types::DATE_IMMUTABLE)
                ->orderBy('t.id', SortDirection::Ascending->value)
                ->setMaxResults(max(1, $batchSize))
                ->getQuery()
                ->getArrayResult();
            $ids    = array_map(static fn (array $row): string => $row['id'], $rows);
            $events = 0;
            if ($ids !== []) {
                $events = (int) TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
                    ->delete(TimesheetEvent::class, 'e')
                    ->where('IDENTITY(e.timesheet) IN (:ids)')
                    ->setParameter('ids', $ids)
                    ->getQuery(), $this->entityManager);
                TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
                    ->delete(Timesheet::class, 't')
                    ->where('t.id IN (:ids)')
                    ->setParameter('ids', $ids)
                    ->getQuery(), $this->entityManager);
            }

            return [$ledger, $events];
        });
        $this->detachPurged($ids, $ledgerIds);

        return ['timesheets' => count($ids), 'events' => $events, 'ledger' => $ledger];
    }

    /**
     * Since 1.22.1 (audit NL): detaches the managed timesheets with these ids, the managed audit rows of those timesheets
     * and the managed ledger lines with these ids (deleted or marked `purged_before`); every other managed entity, the
     * host's included, stays managed with its pending changes.
     *
     * @param list<string> $timesheetIds
     * @param list<string> $ledgerIds
     */
    private function detachPurged(array $timesheetIds, array $ledgerIds): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $timesheets = [];
        foreach ($timesheetIds as $id) {
            $managed = $unitOfWork->tryGetById($id, Timesheet::class);
            if ($managed !== false) {
                $timesheets[spl_object_id($managed)] = $managed;
            }
        }
        if ($timesheets !== []) {
            foreach ($unitOfWork->getIdentityMap()[TimesheetEvent::class] ?? [] as $event) {
                if ($event instanceof TimesheetEvent && isset($timesheets[spl_object_id($event->getTimesheet())])) {
                    $this->entityManager->detach($event);
                }
            }
            foreach ($timesheets as $timesheet) {
                $this->entityManager->detach($timesheet);
            }
        }
        foreach ($ledgerIds as $id) {
            $managed = $unitOfWork->tryGetById($id, BalanceLedgerLine::class);
            if ($managed !== false) {
                $this->entityManager->detach($managed);
            }
        }
    }

    /**
     * Deletes, per chain with lines effective before the date, the longest chain-order prefix of such lines and marks
     * the first line kept; returns the lines deleted and adds the ids of the lines deleted or marked to `$touched`. Chain
     * order follows the links ({@see self::chainOrder()}).
     *
     * @param list<string> $touched
     *
     * @param-out list<string> $touched
     */
    private function purgeLedgerPrefixes(DateTimeImmutable $before, array &$touched): int
    {
        $chains = $this->exactChains($this->entityManager->createQueryBuilder()
            ->from(BalanceLedgerLine::class, 'l')
            ->where('l.effectiveDate < :before')
            ->setParameter('before', $before, Types::DATE_IMMUTABLE));
        $deleted = 0;
        // Since 1.24.1 (REQ-SEC-006): chains are told apart byte for byte in PHP (a SQL DISTINCT on a still-folding
        // column merged `acme` and `Acme`), and each chain keeps only its own lines.
        foreach ($chains as $chain) {
            /** @var list<array{id: string, ownerRef: string, scopeKey: string, effectiveDate: DateTimeImmutable, hash: string, prevHash: ?string, purgedBefore: ?DateTimeImmutable}> $all */
            $all = $this->entityManager->createQueryBuilder()
                ->select('l.id AS id', 'l.ownerRef AS ownerRef', 'l.scopeKey AS scopeKey', 'l.effectiveDate AS effectiveDate', 'l.hash AS hash', 'l.prevHash AS prevHash', 'l.purgedBefore AS purgedBefore')
                ->from(BalanceLedgerLine::class, 'l')
                ->where('l.ownerRef = :owner')
                ->andWhere('l.scopeKey = :scope')
                ->setParameter('owner', $chain['ownerRef'])
                ->setParameter('scope', $chain['scopeKey'])
                ->orderBy('l.createdAt', SortDirection::Ascending->value)
                ->addOrderBy('l.id', SortDirection::Ascending->value)
                ->getQuery()
                ->getArrayResult();
            $lines  = array_values(array_filter($all, static fn (array $line): bool => $line['ownerRef'] === $chain['ownerRef'] && $line['scopeKey'] === $chain['scopeKey']));
            $prefix = [];
            $keep   = null;
            foreach ($this->chainOrder($lines) as $line) {
                if ($line['effectiveDate']->format('Y-m-d') >= $before->format('Y-m-d')) {
                    $keep = $line['id'];
                    break;
                }
                $prefix[] = $line['id'];
            }
            if ($prefix === []) {
                continue;
            }
            $touched = [...$touched, ...$prefix];
            if ($keep !== null) {
                $touched[] = $keep;
            }
            foreach (array_chunk($prefix, self::IDS_PER_QUERY) as $chunk) {
                $deleted += (int) TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
                    ->delete(BalanceLedgerLine::class, 'l')
                    ->where('l.id IN (:ids)')
                    ->setParameter('ids', $chunk)
                    ->getQuery(), $this->entityManager);
            }
            if ($keep !== null) {
                TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
                    ->update(BalanceLedgerLine::class, 'l')
                    ->set('l.purgedBefore', ':before')
                    ->where('l.id = :id')
                    ->setParameter('before', $before, Types::DATE_IMMUTABLE)
                    ->setParameter('id', $keep)
                    ->getQuery(), $this->entityManager);
            }
        }

        return $deleted;
    }

    /**
     * Since 1.17.1 (audit HT-L1): a chain's lines in chain order, not in sort order. From each start (the first line, or the
     * line marked `purged_before`), in sort order, the links are followed to the end; lines that no start reaches (a line
     * deleted by hand before them) follow in sort order, as before. A line written on a clock behind sorts before the line
     * it follows, so a prefix taken in sort order could delete it and keep its predecessor, and `verify` would then report
     * the next line as not linked.
     *
     * @template T of array{id: string, hash: string, prevHash: ?string, purgedBefore: ?DateTimeImmutable}
     *
     * @param list<T> $lines in sort order (`created_at`, `id`)
     *
     * @return list<T>
     */
    private function chainOrder(array $lines): array
    {
        $followers = [];
        foreach ($lines as $index => $line) {
            $followers[$line['prevHash'] ?? ''][] = $index;
        }
        $ordered = [];
        $placed  = [];
        foreach ($lines as $index => $line) {
            if ($line['purgedBefore'] === null && ($line['prevHash'] ?? BalanceLedgerLine::FIRST_LINE_PREV_HASH) !== BalanceLedgerLine::FIRST_LINE_PREV_HASH) {
                continue;
            }
            $at = $index;
            while ($at !== null && !isset($placed[$at])) {
                $placed[$at] = true;
                $ordered[]   = $lines[$at];
                $next        = $followers[$lines[$at]['hash']] ?? [];
                $at          = count($next) === 1 ? $next[0] : null;
            }
        }
        foreach ($lines as $index => $line) {
            if (!isset($placed[$index])) {
                $ordered[] = $line;
            }
        }

        return $ordered;
    }

    /**
     * Ids of the timesheets to verify, keyset by id.
     */
    public function timesheetIds(?string $scopeKey, ?string $ownerRef, string $afterId, int $limit): array
    {
        if ($scopeKey !== null || ($ownerRef !== null && ExactUserIds::applies($this->entityManager, Timesheet::class))) {
            return $this->exactTimesheetIds($scopeKey, $ownerRef, $afterId, max(1, $limit));
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('t.id AS id')
            ->from(Timesheet::class, 't')
            ->where('t.id > :after')
            ->setParameter('after', $afterId)
            ->orderBy('t.id', SortDirection::Ascending->value)
            ->setMaxResults(max(1, $limit));
        if ($ownerRef !== null) {
            $query->andWhere('t.ownerRef = :owner')->setParameter('owner', $ownerRef);
        }

        /** @var list<array{id: string}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return array_column($rows, 'id');
    }

    /**
     * Since 1.23.1 (id user mapping, audit OA-R1): {@see self::timesheetIds()} with the owner reference re-checked byte for
     * byte; it reads on until it has `$limit` ids or no row is left, so a look-alike row never ends a caller's paging early.
     * Since 1.24.1 (REQ-SEC-006) the scope key too, with every user mapping (the owner reference only with the id mapping).
     *
     * @return list<string>
     */
    private function exactTimesheetIds(?string $scopeKey, ?string $ownerRef, string $afterId, int $limit): array
    {
        $exactOwner = $ownerRef !== null && ExactUserIds::applies($this->entityManager, Timesheet::class);
        $kept       = [];
        do {
            $query = $this->entityManager->createQueryBuilder()
                ->select('t.id AS id', 't.ownerRef AS ownerRef', 't.scopeKey AS scopeKey')
                ->from(Timesheet::class, 't')
                ->where('t.id > :after')
                ->setParameter('after', $afterId)
                ->orderBy('t.id', SortDirection::Ascending->value)
                ->setMaxResults($limit);
            if ($ownerRef !== null) {
                $query->andWhere('t.ownerRef = :owner')->setParameter('owner', $ownerRef);
            }
            if ($scopeKey !== null) {
                $query->andWhere('t.scopeKey = :scope')->setParameter('scope', $scopeKey);
            }
            /** @var list<array{id: string, ownerRef: string, scopeKey: string}> $rows */
            $rows = $query->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $afterId = $row['id'];
                if ((!$exactOwner || $row['ownerRef'] === $ownerRef) && ($scopeKey === null || $row['scopeKey'] === $scopeKey)) {
                    $kept[] = $row['id'];
                    if (count($kept) === $limit) {
                        return $kept;
                    }
                }
            }
        } while (count($rows) === $limit);

        return $kept;
    }

    /**
     * Ledger chains to verify.
     */
    public function ledgerChains(?string $scopeKey, ?string $ownerRef): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(BalanceLedgerLine::class, 'l');
        if ($scopeKey !== null) {
            $query->andWhere('l.scopeKey = :scope')->setParameter('scope', $scopeKey);
        }
        if ($ownerRef !== null) {
            $query->andWhere('l.ownerRef = :owner')->setParameter('owner', $ownerRef);
        }

        $rows = $this->exactChains($query);
        usort($rows, static fn (array $a, array $b): int => [$a['ownerRef'], $a['scopeKey']] <=> [$b['ownerRef'], $b['scopeKey']]);
        if ($scopeKey !== null) {
            // Since 1.24.1 (REQ-SEC-006): only the chains of this scope key, byte for byte.
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['scopeKey'] === $scopeKey));
        }
        if ($ownerRef === null || !ExactUserIds::applies($this->entityManager, BalanceLedgerLine::class)) {
            return $rows;
        }

        // Since 1.23.1 (id user mapping, audit OA-R1): only the chains of this owner reference, byte for byte.
        return array_values(array_filter($rows, static fn (array $row): bool => $row['ownerRef'] === $ownerRef));
    }

    /**
     * Since 1.24.1 (REQ-SEC-006): the distinct (owner reference, scope key) pairs of the ledger lines the query (alias
     * `l`) matches, byte for byte (a SQL `DISTINCT` on a folding collation would merge look-alike chains). Since audit OM
     * TT-I1 the lines are read in keyset batches of {@see self::IDS_PER_QUERY}; only the distinct pairs stay in memory.
     *
     * @return list<array{ownerRef: string, scopeKey: string}>
     */
    private function exactChains(QueryBuilder $query): array
    {
        $query->select('l.id AS id', 'l.ownerRef AS ownerRef', 'l.scopeKey AS scopeKey')
            ->andWhere('l.id > :afterLine')
            ->orderBy('l.id', SortDirection::Ascending->value)
            ->setMaxResults(self::IDS_PER_QUERY);
        $chains = [];
        $after  = '';
        do {
            /** @var list<array{id: string, ownerRef: string, scopeKey: string}> $rows */
            $rows = $query->setParameter('afterLine', $after)->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $after                                                       = $row['id'];
                $chains[implode("\0", [$row['ownerRef'], $row['scopeKey']])] = ['ownerRef' => $row['ownerRef'], 'scopeKey' => $row['scopeKey']];
            }
        } while (count($rows) === self::IDS_PER_QUERY);

        return array_values($chains);
    }
}
