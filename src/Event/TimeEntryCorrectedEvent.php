<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Since 1.40.0 ({@see TimeTrackEvents::TIME_ENTRY_CORRECTED}): an entry was corrected through
 * {@see TimeEntryOperationsInterface::correct()} — its values before and after and the changed columns. Dispatched after
 * the bundle's unit (inside a transaction you opened: before your commit), once per real change. Ids, scalars and
 * read models only (REQ-ARCH-001 rule 4); never the entity or the user.
 *
 * Since 2.5.0 it also carries the change in ChangeSet shape (`$changeSet`, `{field: {from, to}}`, see
 * {@see EntryChangeSet}), who made it (`$actorId`), the channel, the reason and the correlation id of the request; the
 * same change is stored as a revision row (`time_track_entry_revisions`).
 */
final class TimeEntryCorrectedEvent extends Event
{
    /**
     * @param string $entryId Id of the entry
     * @param string $ownerId Id of the entry owner
     * @param TimeEntryRecord $before The entry before the correction
     * @param TimeEntryRecord $after The entry after it
     * @param list<string> $changedFields The changed columns (`started_at`, `ended_at`, `duration_seconds`, `metadata`; since 2.1.0 also `subject`, `activity_type_key`)
     * @param DateTimeImmutable $occurredAt When it was corrected
     * @param array<string, array{from: mixed, to: mixed}> $changeSet Since 2.5.0: the change, `{field: {from, to}}`
     * @param string|null $actorId Since 2.5.0: who corrected it (null = before 2.5.0 callers)
     * @param string|null $channel Since 2.5.0: `web`, `desktop`, `extension`, `api`, `mcp`, `cli` or `system`
     * @param string|null $reason Since 2.5.0: the reason given
     * @param string|null $correlationId Since 2.5.0: the correlation id of the request, message or command
     */
    public function __construct(
        public readonly string $entryId,
        public readonly string $ownerId,
        public readonly TimeEntryRecord $before,
        public readonly TimeEntryRecord $after,
        public readonly array $changedFields,
        public readonly DateTimeImmutable $occurredAt,
        public readonly array $changeSet = [],
        public readonly ?string $actorId = null,
        public readonly ?string $channel = null,
        public readonly ?string $reason = null,
        public readonly ?string $correlationId = null,
    ) {
    }
}
