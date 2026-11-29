<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Service\TimeEntryDeletionService;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Since 2.5.0 ({@see TimeTrackEvents::TIME_ENTRY_DELETED}): a live entry was deleted through
 * {@see TimeEntryDeletionService} (the client API `DELETE entries/{id}`, or host code). The record of the deletion: who,
 * when, and what the entry was (owner, task, scope, times, seconds, source). Dispatched after the bundle's unit (inside a
 * transaction you opened: before your commit), once per deleted entry. Ids and scalars only (REQ-ARCH-001 rule 4); the
 * bundle has no audit table, so hosts store this event. Hosts that keep task totals subtract `durationSeconds` from
 * `taskId`. While activity monitoring is configured, the bundle also turns it into a
 * {@see MonitoringSpanDiscardedEvent} (`entry_deleted`, `[startedAt, endedAt)`) so the host deletes the evidence of that
 * span.
 */
final class TimeEntryDeletedEvent extends Event
{
    /**
     * @param string $entryId Id of the deleted entry
     * @param string $ownerId Id of the entry owner
     * @param string $actorId Id of the user who deleted it (the owner on the client API)
     * @param string|null $taskId Task of the entry (null = an entry without a task)
     * @param string|null $scopeKey Tenant scope of the entry
     * @param DateTimeImmutable $startedAt Start of the entry
     * @param DateTimeImmutable $endedAt End of the entry
     * @param int $durationSeconds Seconds the entry counted
     * @param string $source Source of the entry (`TimeEntrySource` value: `desktop`, `extension`, `web`, `manual`, …)
     * @param DateTimeImmutable $occurredAt When it was deleted
     * @param string $via Where the deletion came from: `api` (client API) or `host` (a host call of the service)
     */
    public function __construct(
        private readonly TimeTrackUserRef $owner,
        public readonly string $entryId,
        public readonly string $ownerId,
        public readonly string $actorId,
        public readonly ?string $taskId,
        public readonly ?string $scopeKey,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $endedAt,
        public readonly int $durationSeconds,
        public readonly string $source,
        public readonly DateTimeImmutable $occurredAt,
        public readonly string $via = 'host',
    ) {
    }

    /**
     * The owner as a user reference (class, id, identifier), for listeners that call a port of the bundle.
     */
    public function userRef(): TimeTrackUserRef
    {
        return $this->owner;
    }
}
