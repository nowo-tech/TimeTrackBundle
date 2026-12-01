<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

/**
 * Since 2.8.0 (Beacon spec 273, TT-1): optional extra of a {@see TimesheetScopePolicyInterface} service
 * (`timesheets.scope_provider`): one scope by its key, whoever asks. The timesheet service resolves the scope of a
 * period (its {@see TimesheetScope::$periods}) through it; without it, through the acting user's own scopes
 * ({@see TimesheetScopePolicyInterface::scopesOf()}), so an approver or a command that is not in the scope would see
 * `timesheets.period` there. Implement it when scopes carry their own periods.
 *
 * It never grants anything (access stays the access guard's). Read-only, cheap and stateless between calls (FrankenPHP
 * worker mode, kernel reset false).
 */
interface TimesheetScopeLookupInterface
{
    /**
     * The scope with this key, or null when it does not exist.
     */
    public function scope(string $scopeKey): ?TimesheetScope;
}
