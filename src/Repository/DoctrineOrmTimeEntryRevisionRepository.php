<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Doctrine\Common\Collections\Order as SortDirection;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;

/**
 * Since 2.5.0: Doctrine ORM store of entry revisions (append and read only), on the bundle's entity manager. Stateless.
 */
final readonly class DoctrineOrmTimeEntryRevisionRepository implements TimeEntryRevisionRepositoryInterface
{
    /**
     * Receives the bundle's entity manager.
     */
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function append(TimeEntryRevision $revision): void
    {
        $this->entityManager->persist($revision);
    }

    /**
     * {@inheritDoc}
     */
    public function lastSeq(string $entryId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('MAX(r.seq)')
            ->from(TimeEntryRevision::class, 'r')
            ->where('IDENTITY(r.entry) = :id')
            ->setParameter('id', $entryId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * {@inheritDoc}
     */
    public function forEntry(string $entryId): array
    {
        /** @var list<TimeEntryRevision> $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(TimeEntryRevision::class, 'r')
            ->where('IDENTITY(r.entry) = :id')
            ->setParameter('id', $entryId)
            ->orderBy('r.seq', SortDirection::Ascending->value)
            ->getQuery()
            ->getResult();

        return $result;
    }
}
