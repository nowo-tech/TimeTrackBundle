<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Entity\Timesheet;

/**
 * Since 2.8.0 (audit ZGZ-L1): optional store capability for the period lock of entries with no owner and no person
 * reference. A scope that no longer keeps timesheets still has the submitted and locked timesheets of its past periods,
 * whose data must not change; the guard looks for any of them, of anybody, covering the entry. Without this capability
 * such an entry stays read-only (fail closed). The Doctrine store implements it.
 */
interface ScopeGuardTimesheetRepositoryInterface
{
    /**
     * Timesheets of any owner in the scope (exact key) that are locked or submitted and overlap the local dates.
     *
     * @return list<Timesheet>
     */
    public function findGuardingInScope(string $scopeKey, string $fromDate, string $toDate): array;
}
