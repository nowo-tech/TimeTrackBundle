<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

/**
 * Since 2.8.0 (Beacon spec 273, TT-6): optional extra of a {@see TimesheetScopePolicyInterface} service
 * (`timesheets.scope_provider`). It tells the period lock which scopes keep timesheets, so an entry with no owner and
 * no person reference (an import of nobody) stays writable where no timesheet can exist. Without it such an entry is
 * read-only in every scope while timesheets are on (fail closed, as up to 2.7), and with a null scope it always is.
 *
 * Read-only, cheap (asked per ownerless row a write or a removal touches) and stateless between calls (FrankenPHP worker
 * mode, kernel reset false).
 */
interface TimesheetScopeActivityInterface
{
    /**
     * Whether the scope keeps timesheets now (false = no lock can exist there). An unknown scope must answer true.
     */
    public function hasTimesheets(string $scopeKey): bool;
}
