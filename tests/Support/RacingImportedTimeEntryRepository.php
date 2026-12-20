<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryRemoval;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryScope;
use Nowo\TimeTrackBundle\Port\Internal\ImportedTimeEntryRepositoryInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Delegating store whose next {@see self::findByExternal()} misses once: as when a concurrent import inserted that
 * identity after this run read it, so the flush hits the unique `(external_source, external_id)` index.
 *
 * Since 2.12.2 (audit ZNJ-v-I4): the next `$transientSaves` {@see self::saveAll()} calls fail transiently before
 * anything is written (MariaDB error 1020, a deadlock), and with `$unusableAfterFailure` the store then refuses a retry.
 */
final class RacingImportedTimeEntryRepository implements ImportedTimeEntryRepositoryInterface
{
    private int $staleReads = 0;

    public int $saveAllCalls = 0;

    public int $transientSaves = 0;

    public bool $unusableAfterFailure = false;

    private bool $failed = false;

    public function __construct(
        private readonly ImportedTimeEntryRepositoryInterface $inner,
    ) {
    }

    public function staleReads(int $count): void
    {
        $this->staleReads = $count;
    }

    public function findByExternal(string $externalSource, string $externalId): ?TimeEntry
    {
        if ($this->staleReads > 0) {
            --$this->staleReads;

            return null;
        }

        return $this->inner->findByExternal($externalSource, $externalId);
    }

    public function findByExternalSource(string $externalSource, int $batchSize = 500): iterable
    {
        return $this->inner->findByExternalSource($externalSource, $batchSize);
    }

    public function findLiveByUserAndPeriod(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->inner->findLiveByUserAndPeriod($userId, $from, $to);
    }

    public function findLivePageByUsersAndPeriod(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to, int $offset, int $limit): array
    {
        return $this->inner->findLivePageByUsersAndPeriod($userIds, $from, $to, $offset, $limit);
    }

    public function countLiveByUsersAndPeriod(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return $this->inner->countLiveByUsersAndPeriod($userIds, $from, $to);
    }

    public function saveAll(array $entries): void
    {
        ++$this->saveAllCalls;
        if ($this->transientSaves > 0) {
            --$this->transientSaves;
            $this->failed = true;

            throw new TransientStorageFailure(1);
        }
        $this->inner->saveAll($entries);
    }

    public function removeImported(ImportedTimeEntryScope $scope, int $batchSize = 500): ImportedTimeEntryRemoval
    {
        return $this->inner->removeImported($scope, $batchSize);
    }

    public function findPageByUsersAndPeriod(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to, int $offset, int $limit): array
    {
        return $this->inner->findPageByUsersAndPeriod($userIds, $from, $to, $offset, $limit);
    }

    public function countByUsersAndPeriod(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return $this->inner->countByUsersAndPeriod($userIds, $from, $to);
    }

    public function save(TimeEntry $entry): void
    {
        $this->inner->save($entry);
    }

    public function findByUserAndPeriod(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->inner->findByUserAndPeriod($userId, $from, $to);
    }

    public function canRetryAfterFailedSave(): bool
    {
        if ($this->failed && $this->unusableAfterFailure) {
            return false;
        }

        return $this->inner->canRetryAfterFailedSave();
    }

    public function attachUser(UserInterface $user): UserInterface
    {
        return $this->inner->attachUser($user);
    }
}
