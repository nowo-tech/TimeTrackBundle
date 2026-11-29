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
use function count;
use function is_array;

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
            /** @var list<array{id: string, changes: mixed, reason: string|null}> $rows */
            $rows = $entityManager->createQueryBuilder()
                ->select('r.id AS id', 'r.changes AS changes', 'r.reason AS reason')
                ->from(TimeEntryRevision::class, 'r')
                ->where('IDENTITY(r.entry) IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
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
            TimeTrackSavepoint::execute($entityManager->createQueryBuilder()
                ->update(TimeEntry::class, 'e')
                ->set('e.voidReason', 'NULL')
                ->where('e.id IN (:ids)')
                ->andWhere('e.voidReason IS NOT NULL')
                ->setParameter('ids', $chunk)
                ->getQuery(), $entityManager);
        }

        return $changed;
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
