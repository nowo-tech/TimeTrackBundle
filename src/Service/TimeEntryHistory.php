<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use Nowo\TimeTrackBundle\Access\ExactTimeEntryLookup;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAccessGuard;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Since 2.5.0: the history of one entry — its corrections, voids and unvoids in timeline order — for whoever may see
 * the entry ({@see TeamAccessGuard::canViewEntry()}: the owner, an admin role, a manager with
 * `security.manager_can_view_entries`, or whoever a `view` access-check listener grants), and also whoever may see the
 * owner's timesheet in the entry's scope ({@see TimesheetAccessGuard::canView()}: the approvers). Used by
 * the client API (`GET entries/{id}/revisions`) and the web UI (the history panel). Read-only; stateless.
 */
final readonly class TimeEntryHistory
{
    /**
     * Receives the stores and the access guard.
     */
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private TimeEntryRevisionRepositoryInterface $revisions,
        private TeamAccessGuard $accessGuard,
        private ?TimesheetAccessGuard $timesheetAccess = null,
    ) {
    }

    /**
     * The entry and its revisions, or null when there is no entry with exactly this id or the viewer may not see it
     * (one answer: no existence oracle).
     *
     * @return array{entry: TimeEntry, revisions: list<TimeEntryRevision>}|null
     */
    public function forViewer(UserInterface $viewer, string $entryId): ?array
    {
        $entry = ExactTimeEntryLookup::find($this->entries, $entryId);
        if (!$entry instanceof TimeEntry || !$this->mayView($viewer, $entry)) {
            return null;
        }

        return ['entry' => $entry, 'revisions' => $this->revisions->forEntry($entry->getId())];
    }

    private function mayView(UserInterface $viewer, TimeEntry $entry): bool
    {
        if ($this->accessGuard->canViewEntry($viewer, $entry)) {
            return true;
        }
        $owner = $entry->getUserId();
        $scope = $entry->getScopeKey();

        return $owner !== null && $scope !== null && $this->timesheetAccess?->canView($viewer, $owner, $scope) === true;
    }
}
