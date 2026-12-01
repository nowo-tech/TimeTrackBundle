<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

/**
 * Since 2.8.0 (Beacon spec 273, TT-6): optional extra of a {@see TimesheetScopePolicyInterface} service
 * (`timesheets.scope_provider`). It tells the period lock which scopes keep timesheets, so an entry with no owner and
 * no person reference (an import of nobody) stays writable where no timesheet covers it. Without it such an entry is
 * read-only in every scope while timesheets are on (fail closed, as up to 2.7), and with a null scope it always is.
 *
 * Read-only, cheap (asked per ownerless row a write or a removal touches) and stateless between calls (FrankenPHP worker
 * mode, kernel reset false).
 */
interface TimesheetScopeActivityInterface
{
    /**
     * Whether the scope keeps timesheets **now**: true when timesheets are on there (new periods may be submitted and
     * locked), and for a scope the host does not know. False only means no new timesheet arises in that scope; since
     * 2.8.0 (audit ZGZ-L1) the submitted and locked timesheets it kept from earlier periods still lock the ownerless
     * entries they cover (the bundle checks them itself), so turning timesheets off never reopens approved data.
     */
    public function hasTimesheets(string $scopeKey): bool;
}
