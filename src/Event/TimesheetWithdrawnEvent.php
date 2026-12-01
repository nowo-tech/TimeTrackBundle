<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use Nowo\TimeTrackBundle\Enum\AuditClient;
use Nowo\TimeTrackBundle\Enum\TimesheetActorRole;
use Nowo\TimeTrackBundle\Enum\TimesheetStatus;

/**
 * Since 2.8.0 (Beacon spec 273, TT-2): the owner withdrew a submitted timesheet ({@see TimeTrackEvents::TIMESHEET_WITHDRAWN}),
 * with the reason they gave (`timesheets.withdraw_reason`). A {@see TimesheetTransitionEvent}, so listeners of that class
 * keep working. The reason is the owner's own text, already cleaned and at most 1000 characters: show it to the
 * approvers, never log it.
 */
final class TimesheetWithdrawnEvent extends TimesheetTransitionEvent
{
    /**
     * @param array<string, mixed>|null $totals Always null for a withdraw
     * @param string|null $comment The owner's reason (null = none)
     */
    public function __construct(
        string $timesheetId,
        string $ownerRef,
        string $scopeKey,
        string $periodKey,
        TimesheetStatus $fromStatus,
        TimesheetStatus $toStatus,
        ?string $actorRef,
        TimesheetActorRole $actorRole,
        AuditClient $client,
        ?array $totals,
        private readonly ?string $comment = null,
    ) {
        parent::__construct($timesheetId, $ownerRef, $scopeKey, $periodKey, $fromStatus, $toStatus, $actorRef, $actorRole, $client, $totals, $comment !== null);
    }

    /**
     * The owner's reason for the withdraw, or null when none was given.
     */
    public function getComment(): ?string
    {
        return $this->comment;
    }
}
