<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED, {@see TimeTrackEvents::TIME_ENTRIES_IMPORTED_VOIDED} /
 * {@see TimeTrackEvents::TIME_ENTRIES_IMPORTED_UNVOIDED}): one batch of a bulk void or unvoid of imported entries
 * ({@see ImportedTimeEntryVoidService}) changed entries. Dispatched once per batch that changed at least one entry, after
 * its unit committed; each entry also got a revision row. Ids, scalars and counts only — never a description, a task
 * title or a person's name (REQ-ARCH-001 rule 4). Store it if you keep an audit trail.
 */
final class ImportedTimeEntriesVoidedEvent extends Event
{
    /**
     * @param string $externalSource The source of the criteria
     * @param string $criteriaKind The narrowest filter: `person`, `owner`, `task` or `source`
     * @param string|null $taskId The task filter (null = none)
     * @param string|null $ownerId The owner filter (user id; null = none)
     * @param string|null $personRef The person filter (null = none)
     * @param int $count Entries this batch voided (or unvoided)
     * @param int $skipped Entries of this batch left as they were
     * @param array<string, int> $secondsByTask Seconds changed per task id (`''` = without a task), for hosts that keep task totals
     * @param string $actorId Id of the user who asked
     * @param string $reason The reason given
     * @param bool $unvoided Whether the batch unvoided (false = voided)
     * @param string|null $correlationId The correlation id of the request, message or command
     * @param DateTimeImmutable $occurredAt When it happened
     */
    public function __construct(
        public readonly string $externalSource,
        public readonly string $criteriaKind,
        public readonly ?string $taskId,
        public readonly ?string $ownerId,
        public readonly ?string $personRef,
        public readonly int $count,
        public readonly int $skipped,
        public readonly array $secondsByTask,
        public readonly string $actorId,
        public readonly string $reason,
        public readonly bool $unvoided,
        public readonly ?string $correlationId,
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }
}
