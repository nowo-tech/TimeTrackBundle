<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Timesheet;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Port\Ports;
use Nowo\TimeTrackBundle\Port\TimesheetScopePolicyGate;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetRepository;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeActivityInterface;
use PHPUnit\Framework\TestCase;

/**
 * Since 2.8.0 (Beacon spec 273, TT-6): an entry with no owner and no person reference is read-only only where a
 * timesheet can exist; a null scope and a policy without {@see TimesheetScopeActivityInterface}
 * fail closed, as up to 2.7.
 */
final class OwnerlessEntryLockTest extends TestCase
{
    public function testAnOwnerlessEntryIsWritableOnlyInAScopeWithoutTimesheets(): void
    {
        $policy = new PeriodScopePolicy(active: ['org-on'], failing: ['org-down']);
        $guard  = new PeriodLockGuard(new InMemoryTimesheetRepository(), true, null, null, new TimesheetScopePolicyGate($policy));
        $at     = new DateTimeImmutable('2026-11-04 09:00:00Z');

        self::assertTrue($guard->isEntryWritable($this->ownerless('org-off')), 'a scope without timesheets');
        self::assertFalse($guard->isEntryWritable($this->ownerless('org-on')), 'a scope with timesheets');
        self::assertFalse($guard->isEntryWritable($this->ownerless(null)), 'a null scope fails closed');
        self::assertFalse($guard->isEntryWritable($this->ownerless('org-down')), 'a failing policy fails closed');

        self::assertFalse($guard->isRowBlocked(null, null, 'org-off', $at));
        self::assertTrue($guard->isRowBlocked(null, null, 'org-on', $at));
        self::assertTrue($guard->isRowBlocked(null, null, null, $at));
        self::assertFalse($guard->isMoveBlocked(null, null, 'org-off', $at));
        self::assertTrue($guard->isMoveBlocked(null, null, 'org-on', $at));

        $off = $this->ownerless('org-off');
        $on  = $this->ownerless('org-on');
        self::assertSame([$on->getId() => true], $guard->blockedEntryIds([$off, $on]));

        // The policy itself (a bundle default or a hand-built guard) is asked the same way.
        $direct = new PeriodLockGuard(new InMemoryTimesheetRepository(), true, null, null, $policy);
        self::assertFalse($direct->isOwnerlessBlocked('org-off'));
        self::assertSame($policy, Ports::scopeActivity($policy));
        self::assertSame($policy, Ports::scopeLookup(new TimesheetScopePolicyGate($policy)));
        self::assertSame($policy, Ports::contextScopes(new TimesheetScopePolicyGate($policy)));
    }

    public function testWithoutTheActivityExtraAnOwnerlessEntryStaysReadOnlyEverywhere(): void
    {
        foreach ([null, new FixedScopeProvider()] as $provider) {
            $guard = new PeriodLockGuard(new InMemoryTimesheetRepository(), true, null, null, $provider);
            self::assertFalse($guard->isEntryWritable($this->ownerless('org-off')));
            self::assertTrue($guard->isOwnerlessBlocked('org-off'));
        }
        self::assertNull(Ports::scopeActivity(new FixedScopeProvider()));
        self::assertNull(Ports::scopeLookup(null));
        self::assertNull(Ports::contextScopes(new FixedScopeProvider()));
    }

    private function ownerless(?string $scopeKey): TimeEntry
    {
        return (new TimeEntry(null, 'task-1', 'T', null, new DateTimeImmutable('2026-11-04 09:00:00Z'), new DateTimeImmutable('2026-11-04 10:00:00Z'), 3600, TimeEntrySource::Web))->assignScopeKey($scopeKey);
    }
}
