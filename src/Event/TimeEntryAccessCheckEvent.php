<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use Nowo\TimeTrackBundle\Dto\TimeEntryView;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entry\EntryMetadataRules;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\Event;

use function max;
use function min;

/**
 * Lets listeners grant or deny an action on a time entry (fine-grained ACL).
 *
 * Since 2.6.0 an `edit` / `edit_billable` check of the bundle's own write paths says which change it guards
 * ({@see self::getChange()}: correct, billable, void, unvoid; null = a generic edit check), and a listener answering a
 * correction may set the correction window ({@see self::setMaxAgeDays()}), which then replaces
 * `manual_entries.max_age_days` for that correction. A listener that ignores both behaves as before. The event carries
 * the change kind, not the channel: a widened window applies to every path that asks the check (read the request or
 * token from your own context when it must differ per channel).
 */
final class TimeEntryAccessCheckEvent extends Event
{
    /** Since 2.6.0: the correction window a listener answered (null = none). */
    private ?int $maxAgeDays = null;

    /**
     * Creates the check for a user, an entry and an action (`view`, `edit`, ...).
     *
     * @param TimeEntryChangeKind|null $change Since 2.6.0: the change an `edit` / `edit_billable` check guards (null = generic)
     */
    public function __construct(
        private readonly UserInterface $user,
        private readonly TimeEntry $entry,
        private readonly string $action,
        private bool $granted,
        private readonly ?TimeEntryChangeKind $change = null,
    ) {
    }

    /**
     * Since 2.6.0: the change this `edit` / `edit_billable` check guards — {@see TimeEntryChangeKind::Correct},
     * `Billable`, `Void` or `Unvoid` — or null for a generic check (`view`, `delete_imported`, host code asking without
     * a kind). Since 2.9.0 the `void_imported` check carries `Void` or `Unvoid`.
     */
    public function getChange(): ?TimeEntryChangeKind
    {
        return $this->change;
    }

    /**
     * Since 2.6.0: for a correction ({@see TimeEntryChangeKind::Correct}), the oldest new start allowed, in days back from
     * now (0 to {@see EntryMetadataRules::MAX_AGE_DAYS_CAP}); it replaces `manual_entries.max_age_days` for this
     * correction (the last value set wins; the ids-only check starts from it). Ignored for other changes. A start that
     * does not change is never checked against an age.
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
     * Since 2.6.0: the correction window a listener set ({@see self::setMaxAgeDays()}), null when none did.
     */
    public function getMaxAgeDays(): ?int
    {
        return $this->maxAgeDays;
    }

    /**
     * Since 1.23.0: framework-free reference of the user (REQ-ARCH-001 rule 3): class, id, identifier and
     * roles; the object itself through `userRef()->user()`. Built per call: compare with `isSameUserAs()`.
     */
    public function userRef(): TimeTrackUserRef
    {
        return TimeTrackUserRefs::fromUser($this->user);
    }

    /**
     * Time entry concerned.
     */
    public function getEntry(): TimeEntry
    {
        return $this->entry;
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
     * Grants the action.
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

    /** Since 1.18: id of the user, the user asking for access (the actor, not the entry owner: see getEntryView()->userId), as a string (`getId()`). */
    public function getUserId(): string
    {
        return UserIdResolver::getId($this->user);
    }

    /** Since 1.18: id of the entry. */
    public function getEntryId(): string
    {
        return $this->entry->getId();
    }

    /** Since 1.18: scalar snapshot of the entry ({@see TimeEntryView}), so the listener does not hold the entity. */
    public function getEntryView(): TimeEntryView
    {
        return TimeEntryView::fromEntry($this->entry);
    }

    /** Since 1.36.0: id of the entry's task, null for an entry without a task (no board or task to grant it through). */
    public function getTaskId(): ?string
    {
        return $this->entry->taskIdOrNull();
    }

    /**
     * The window bounded to 0 – {@see EntryMetadataRules::MAX_AGE_DAYS_CAP} days.
     */
    private function clamped(int $days): int
    {
        return max(0, min(EntryMetadataRules::MAX_AGE_DAYS_CAP, $days));
    }
}
