<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use SortDirection;

use function array_chunk;
use function array_fill_keys;
use function count;
use function is_array;
use function is_scalar;

/**
 * Since 2.5.0 (audit ZEL-TT-M2): erases the free text an entry's revisions copied — the `note` and `description`
 * values of their change sets become `{"erased": true}` (the field stays, so the timeline still says that the text
 * changed), their `reason` becomes NULL — and the entry's own `void_reason`, by statements only (no entity loaded, no
 * flush), in the caller's unit. Run with every erasure of an entry's free text: personal-data erasure (both modes) and
 * the anonymisation of entries (also by retention). Idempotent. Revisions this entity manager had loaded are detached.
 *
 * @internal
 */
final class RevisionTexts
{
    /** Entry ids bound in one `IN (...)`. */
    private const BATCH = 500;

    /**
     * Erases the texts of the revisions of these entries and their void reasons; returns the number of revisions changed.
     *
     * @param list<string> $entryIds
     */
    public static function erase(EntityManagerInterface $entityManager, array $entryIds): int
    {
        $changed    = 0;
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach (array_chunk($entryIds, self::BATCH) as $chunk) {
            // Since 2.6.0 (audit ZER-TT-I1): entry ids are compared again byte for byte (a folding collation never
            // reaches a look-alike's rows).
            $wanted = array_fill_keys($chunk, true);
            /** @var list<array{id: string, entryId: string, changes: mixed, reason: string|null}> $rows */
            $rows = $entityManager->createQueryBuilder()
                ->select('r.id AS id', 'IDENTITY(r.entry) AS entryId', 'r.changes AS changes', 'r.reason AS reason')
                ->from(TimeEntryRevision::class, 'r')
                ->where('IDENTITY(r.entry) IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                if (!self::isWanted($wanted, $row['entryId'])) {
                    // Needs a case-insensitive collation (MySQL in CI).
                    // @codeCoverageIgnoreStart
                    continue;
                    // @codeCoverageIgnoreEnd
                }
                /** @var array<string, array{from: mixed, to: mixed}> $changes */
                $changes = is_array($row['changes']) ? $row['changes'] : [];
                $erased  = EntryChangeSet::withoutTexts($changes);
                if ($erased !== $changes || $row['reason'] !== null) {
                    $changed += (int) TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                        ->update(TimeEntryRevision::class, 'r')
                        ->set('r.changes', ':changes')
                        ->set('r.reason', 'NULL')
                        ->where('r.id = :id')
                        ->setParameter('changes', $erased, Types::JSON)
                        ->setParameter('id', $row['id'])
                        ->getQuery(), $entityManager);
                }
                $loaded = $unitOfWork->tryGetById($row['id'], TimeEntryRevision::class);
                if ($loaded instanceof TimeEntryRevision) {
                    $entityManager->detach($loaded);
                }
            }
            /** @var list<array{id: string}> $voided */
            $voided = $entityManager->createQueryBuilder()
                ->select('e.id AS id')
                ->from(TimeEntry::class, 'e')
                ->where('e.id IN (:ids)')
                ->andWhere('e.voidReason IS NOT NULL')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getArrayResult();
            foreach ($voided as $row) {
                if (!self::isWanted($wanted, $row['id'])) {
                    // Needs a case-insensitive collation (MySQL in CI).
                    // @codeCoverageIgnoreStart
                    continue;
                    // @codeCoverageIgnoreEnd
                }
                TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                    ->update(TimeEntry::class, 'e')
                    ->set('e.voidReason', 'NULL')
                    ->where('e.id = :id')
                    ->setParameter('id', $row['id'])
                    ->getQuery(), $entityManager);
            }
        }

        return $changed;
    }

    /**
     * Whether the id read back is, byte for byte, one of those asked for (array keys compare strings exactly; only a
     * canonical integer string becomes an integer key, on both sides alike).
     *
     * @param array<array-key, true> $wanted
     */
    private static function isWanted(array $wanted, mixed $id): bool
    {
        return is_scalar($id) && isset($wanted[(string) $id]);
    }

    /**
     * Since 2.5.1 (audit ZEL-v-I1): clears (NULL) the `reason` of every revision this person made, on anyone's entry — the
     * text they wrote goes with them, the revision and its change set stay. Matched by `actor_ref`, compared again byte for
     * byte in PHP (a folding collation never clears a look-alike's), changed by primary key, by keyset on the id; revisions
     * this entity manager had loaded are detached. The `void_reason` of the entries the person voided goes too. Idempotent;
     * returns the number of revisions changed.
     */
    public static function eraseReasonsBy(EntityManagerInterface $entityManager, string $actorRef): int
    {
        $changed    = 0;
        $lastId     = '';
        $unitOfWork = $entityManager->getUnitOfWork();
        do {
            /** @var list<array{id: string, actorRef: string|null}> $rows */
            $rows = $entityManager->createQueryBuilder()
                ->select('r.id AS id', 'r.actorRef AS actorRef')
                ->from(TimeEntryRevision::class, 'r')
                ->where('r.actorRef = :actor')
                ->andWhere('r.reason IS NOT NULL')
                ->andWhere('r.id > :lastId')
                ->setParameter('actor', $actorRef)
                ->setParameter('lastId', $lastId)
                ->orderBy('r.id', SortDirection::Ascending)
                ->setMaxResults(self::BATCH)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                if ($row['actorRef'] !== $actorRef) {
                    // Needs a case-insensitive collation (MySQL in CI).
                    // @codeCoverageIgnoreStart
                    continue;
                    // @codeCoverageIgnoreEnd
                }
                $changed += (int) TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                    ->update(TimeEntryRevision::class, 'r')
                    ->set('r.reason', 'NULL')
                    ->where('r.id = :id')
                    ->setParameter('id', $row['id'])
                    ->getQuery(), $entityManager);
                $loaded = $unitOfWork->tryGetById($row['id'], TimeEntryRevision::class);
                if ($loaded instanceof TimeEntryRevision) {
                    $entityManager->detach($loaded);
                }
            }
        } while (count($rows) === self::BATCH);
        self::eraseVoidReasonsBy($entityManager, $actorRef);

        return $changed;
    }

    /**
     * Since 2.6.0 (moved from the personal-data erasure, where it came in 2.5.0): clears this person as the actor of entry
     * revisions (`actor_ref` NULL, `actor_erased` true) and as who voided or last corrected an entry (`voided_by`,
     * `corrected_by` NULL). Matched by the column, compared again byte for byte in PHP (a folding collation never clears a
     * look-alike's), changed by primary key, by keyset on the id; rows this entity manager had loaded are detached.
     * Idempotent; returns the number of revisions changed.
     */
    public static function eraseActor(EntityManagerInterface $entityManager, string $actorRef): int
    {
        $erased = 0;
        foreach (self::matching($entityManager, TimeEntryRevision::class, 'actorRef', $actorRef) as $id) {
            $erased += (int) TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                ->update(TimeEntryRevision::class, 'r')
                ->set('r.actorRef', 'NULL')
                ->set('r.actorErased', ':erased')
                ->where('r.id = :id')
                ->setParameter('erased', true, Types::BOOLEAN)
                ->setParameter('id', $id)
                ->getQuery(), $entityManager);
            self::detach($entityManager, TimeEntryRevision::class, $id);
        }
        foreach (['voidedBy', 'correctedBy'] as $field) {
            foreach (self::matching($entityManager, TimeEntry::class, $field, $actorRef) as $id) {
                TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                    ->update(TimeEntry::class, 'e')
                    ->set('e.' . $field, 'NULL')
                    ->where('e.id = :id')
                    ->setParameter('id', $id)
                    ->getQuery(), $entityManager);
                self::detach($entityManager, TimeEntry::class, $id);
            }
        }

        return $erased;
    }

    /**
     * The ids of the rows whose field holds exactly this reference, read by keyset on the id in batches and compared
     * again byte for byte.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function matching(EntityManagerInterface $entityManager, string $class, string $field, string $ref): array
    {
        $ids    = [];
        $lastId = '';
        do {
            /** @var list<array{id: string, value: string|null}> $rows */
            $rows = $entityManager->createQueryBuilder()
                ->select('x.id AS id', 'x.' . $field . ' AS value')
                ->from($class, 'x')
                ->where('x.' . $field . ' = :ref')
                ->andWhere('x.id > :lastId')
                ->setParameter('ref', $ref)
                ->setParameter('lastId', $lastId)
                ->orderBy('x.id', SortDirection::Ascending)
                ->setMaxResults(self::BATCH)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                if ($row['value'] === $ref) {
                    $ids[] = $row['id'];
                }
            }
        } while (count($rows) === self::BATCH);

        return $ids;
    }

    /**
     * Detaches the row this entity manager had loaded, if any (a statement changed it behind the manager).
     *
     * @param class-string $class
     */
    private static function detach(EntityManagerInterface $entityManager, string $class, string $id): void
    {
        $loaded = $entityManager->getUnitOfWork()->tryGetById($id, $class);
        if ($loaded instanceof $class) {
            $entityManager->detach($loaded);
        }
    }

    /**
     * The `void_reason` of the entries this person voided (anyone's): the same text as the void revision's reason. The
     * `voided_by` column itself is left to the caller (personal-data erasure clears it). By statement only, as
     * {@see self::erase()} does for the void reasons of erased entries (Doctrine never writes an unchanged field back).
     */
    private static function eraseVoidReasonsBy(EntityManagerInterface $entityManager, string $actorRef): void
    {
        $lastId = '';
        do {
            /** @var list<array{id: string, voidedBy: string|null}> $rows */
            $rows = $entityManager->createQueryBuilder()
                ->select('e.id AS id', 'e.voidedBy AS voidedBy')
                ->from(TimeEntry::class, 'e')
                ->where('e.voidedBy = :actor')
                ->andWhere('e.voidReason IS NOT NULL')
                ->andWhere('e.id > :lastId')
                ->setParameter('actor', $actorRef)
                ->setParameter('lastId', $lastId)
                ->orderBy('e.id', SortDirection::Ascending)
                ->setMaxResults(self::BATCH)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                if ($row['voidedBy'] !== $actorRef) {
                    // Needs a case-insensitive collation (MySQL in CI).
                    // @codeCoverageIgnoreStart
                    continue;
                    // @codeCoverageIgnoreEnd
                }
                TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                    ->update(TimeEntry::class, 'e')
                    ->set('e.voidReason', 'NULL')
                    ->where('e.id = :id')
                    ->setParameter('id', $row['id'])
                    ->getQuery(), $entityManager);
            }
        } while (count($rows) === self::BATCH);
    }
}
