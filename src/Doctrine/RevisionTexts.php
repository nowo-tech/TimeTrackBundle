<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;

use function array_chunk;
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
}
