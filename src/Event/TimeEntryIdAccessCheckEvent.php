<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use Nowo\TimeTrackBundle\Entry\EntryMetadataRules;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Symfony\Contracts\EventDispatcher\Event;

use function max;
use function min;

/**
 * Since 1.37.0 (DDD-host checklist B8, REQ-ARCH-001 rule 3): the ids-only twin of {@see TimeEntryAccessCheckEvent}.
 * It carries scalars only (the actor's id, the entry's id, owner, task and tenant scope), so a listener of a host with a
 * private entity manager decides without holding a bundle entity or a user object.
 *
 * {@see TeamAccessGuard} dispatches it as `nowo_time_track.time_entry.id_access_check`
 * right after {@see TimeEntryAccessCheckEvent}, starting from that event's decision. Whatever a listener says, an entry
 * without a task outside the actor's tenant scopes stays refused (checked again after the listeners), and an edit of an
 * entry in a locked or submitted period stays refused (the period lock is checked last).
 *
 * Since 2.6.0 it carries the change an `edit` / `edit_billable` check guards ({@see self::getChange()}) and the
 * correction window ({@see self::setMaxAgeDays()}), starting from what the entity-based event's listeners set. It
 * carries the change kind, not the channel: a widened window applies to every path that asks the check.
 */
final class TimeEntryIdAccessCheckEvent extends Event
{
    /**
     * @param string $userId id of the actor asking (not the owner: see {@see self::getOwnerId()})
     * @param string $entryId id of the entry
     * @param string|null $ownerId id of the entry's owner (null: ownerless or anonymised)
     * @param string|null $taskId task of the entry (null: an entry without a task)
     * @param string|null $scopeKey tenant scope of the entry (null: none)
     * @param string $action `view`, `edit`, `edit_billable`, `delete_imported` or (since 2.9.0) `void_imported`
     * @param bool $granted the decision so far
     * @param TimeEntryChangeKind|null $change Since 2.6.0: the change an `edit` / `edit_billable` check guards (null = generic)
     * @param int|null $maxAgeDays Since 2.6.0: the correction window set so far (null = none; clamped like {@see self::setMaxAgeDays()})
     */
    public function __construct(
        private readonly string $userId,
        private readonly string $entryId,
        private readonly ?string $ownerId,
        private readonly ?string $taskId,
        private readonly ?string $scopeKey,
        private readonly string $action,
        private bool $granted,
        private readonly ?TimeEntryChangeKind $change = null,
        private ?int $maxAgeDays = null,
    ) {
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->maxAgeDays = $maxAgeDays === null ? null : $this->clamped($maxAgeDays);
    }

    /**
     * Since 2.6.0: the change this `edit` / `edit_billable` check guards ({@see TimeEntryChangeKind}), or null for a
     * generic check.
     */
    public function getChange(): ?TimeEntryChangeKind
    {
        return $this->change;
    }

    /**
     * Since 2.6.0: for a correction, the oldest new start allowed in days (0 to {@see EntryMetadataRules::MAX_AGE_DAYS_CAP});
     * it replaces `manual_entries.max_age_days` for this correction (the last value set wins). Ignored for other changes.
     * A value out of range is clamped (below 0 → 0, above the cap → the cap), so a listener's mistake never turns the
     * access check into an error.
     */
    public function setMaxAgeDays(int $days): void
    {
        // Audit ZER-TT-I3: clamped, never an exception from the access check (a 500 on the route).
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->maxAgeDays = $this->clamped($days);
    }

    /**
     * Since 2.6.0: the correction window set so far (by this event's listeners or the entity-based one's), null when none.
     */
    public function getMaxAgeDays(): ?int
    {
        return $this->maxAgeDays;
    }

    /**
     * Id of the actor asking for the action.
     */
    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * Id of the entry.
     */
    public function getEntryId(): string
    {
        return $this->entryId;
    }

    /**
     * Id of the entry's owner, null for an ownerless or anonymised entry.
     */
    public function getOwnerId(): ?string
    {
        return $this->ownerId;
    }

    /**
     * Task of the entry, null for an entry without a task.
     */
    public function getTaskId(): ?string
    {
        return $this->taskId;
    }

    /**
     * Tenant scope of the entry, null when it has none.
     */
    public function getScopeKey(): ?string
    {
        return $this->scopeKey;
    }

    /**
     * Requested action.
     */
    public function getAction(): string
    {
        return $this->action;
    }

    /**
     * Current decision.
     */
    public function isGranted(): bool
    {
        return $this->granted;
    }

    /**
     * Grants the action (never across tenants for an entry without a task, never past a period lock).
     */
    public function grant(): void
    {
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->granted = true;
    }

    /**
     * Denies the action.
     */
    public function deny(): void
    {
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->granted = false;
    }

    /**
     * The window bounded to 0 – {@see EntryMetadataRules::MAX_AGE_DAYS_CAP} days.
     */
    private function clamped(int $days): int
    {
        return max(0, min(EntryMetadataRules::MAX_AGE_DAYS_CAP, $days));
    }
}
