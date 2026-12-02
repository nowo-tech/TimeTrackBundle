<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Since 2.5.0 ({@see TimeTrackEvents::TIME_ENTRY_VOIDED}): an entry was voided (kept, listed and exported, excluded from every total). Dispatched after the bundle's unit, once
 * per void; the same change is stored as a revision row. Ids, scalars and the ChangeSet (`{"voided": {from, to}}`, see
 * {@see EntryChangeSet}) only (REQ-ARCH-001 rule 4).
 */
final class TimeEntryVoidedEvent extends Event
{
    /**
     * @param string $entryId Id of the entry
     * @param string $ownerId Id of the entry owner (since 2.9.0 `''` for an ownerless imported entry: see `$personRef`)
     * @param string $actorId Id of the user who made the change
     * @param array<string, array{from: mixed, to: mixed}> $changeSet The change, `{field: {from, to}}`
     * @param string $channel `web`, `desktop`, `extension`, `api`, `mcp`, `cli` or `system`
     * @param string|null $reason The reason given
     * @param string|null $correlationId The correlation id of the request, message or command
     * @param DateTimeImmutable $occurredAt When it happened
     * @param DateTimeImmutable $startedAt Start of the entry (the span its monitoring evidence covers)
     * @param DateTimeImmutable $endedAt End of the entry
     * @param int $durationSeconds Seconds the entry counts (for hosts that keep task totals)
     * @param string|null $taskId Task of the entry (null = without a task)
     * @param string|null $personRef Since 2.9.0: the person reference of an ownerless imported entry (null otherwise)
     * @param string|null $externalSource Since 2.9.0: the external source of an imported entry (null = a live entry)
     */
    public function __construct(
        public readonly string $entryId,
        public readonly string $ownerId,
        public readonly string $actorId,
        public readonly array $changeSet,
        public readonly string $channel,
        public readonly ?string $reason,
        public readonly ?string $correlationId,
        public readonly DateTimeImmutable $occurredAt,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $endedAt,
        public readonly int $durationSeconds,
        public readonly ?string $taskId,
        public readonly ?string $personRef = null,
        public readonly ?string $externalSource = null,
    ) {
    }
}
