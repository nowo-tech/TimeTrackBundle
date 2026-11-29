<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Closure;
use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Repository\DeletableTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;

/**
 * Since 2.5.0: an in-memory store that finds, locks and deletes entries by id and runs user transactions (counted).
 */
final class DeletableInMemoryTimeEntryRepository implements TimeEntryRepositoryInterface, DeletableTimeEntryRepositoryInterface
{
    /** @var array<string, TimeEntry> */
    private array $entries = [];

    public int $transactions = 0;

    /** @var list<string> */
    public array $deleted = [];

    /** @var (Closure(TimeEntry): ?TimeEntry)|null what happened to the row meanwhile (a replacement, null = deleted) */
    public ?Closure $meanwhile = null;

    /** Whether `deleteLive()` finds no row to delete. */
    public bool $deletesNothing = false;

    public function save(TimeEntry $entry): void
    {
        $this->entries[$entry->getId()] = $entry;
    }

    public function findByUserAndPeriod(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return [];
    }

    public function findById(string $id): ?TimeEntry
    {
        return $this->entries[$id] ?? null;
    }

    public function findForUpdate(string $id): ?TimeEntry
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry instanceof TimeEntry && $this->meanwhile instanceof Closure) {
            $entry = ($this->meanwhile)($entry);
        }

        return $entry;
    }

    public function inUserTransaction(object $user, callable $operation): mixed
    {
        ++$this->transactions;

        return $operation();
    }

    public function deleteLive(string $id): bool
    {
        if ($this->deletesNothing || !isset($this->entries[$id]) || $this->entries[$id]->isReadOnly()) {
            return false;
        }
        unset($this->entries[$id]);
        $this->deleted[] = $id;

        return true;
    }
}
