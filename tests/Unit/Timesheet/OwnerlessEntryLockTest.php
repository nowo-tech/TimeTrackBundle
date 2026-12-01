<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Timesheet;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Port\Ports;
use Nowo\TimeTrackBundle\Port\TimesheetScopePolicyGate;
use Nowo\TimeTrackBundle\Repository\TimesheetRepositoryInterface;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetRepository;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\SingleScopeProvider;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeActivityInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use PHPUnit\Framework\TestCase;

use function class_implements;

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
        self::assertFalse($direct->isOwnerlessBlocked('org-off', new DateTimeImmutable('2026-11-04 09:00:00Z')));
        self::assertSame($policy, Ports::scopeActivity($policy));
        self::assertSame($policy, Ports::scopeLookup(new TimesheetScopePolicyGate($policy)));
        self::assertSame($policy, Ports::contextScopes(new TimesheetScopePolicyGate($policy)));
    }

    /** Audit ZGZ-L1: a scope that turned timesheets off keeps its approved (and submitted) periods intact. */
    public function testApprovedPeriodsOfAScopeThatTurnedTimesheetsOffStayLocked(): void
    {
        $timesheets = new InMemoryTimesheetRepository();
        $timesheets->save(TimesheetFixtures::locked(new TestUser('8', 'eva@example.com'), 'org-off', '2026-W45'));
        $timesheets->save(TimesheetFixtures::submitted(new TestUser('8', 'eva@example.com'), 'org-off', '2026-W47'));
        $guard = new PeriodLockGuard($timesheets, true, null, null, new PeriodScopePolicy());

        self::assertFalse($guard->isEntryWritable($this->ownerless('org-off')), 'inside an approved week of somebody');
        self::assertTrue($guard->isOwnerlessBlocked('org-off', new DateTimeImmutable('2026-11-18 09:00:00Z')), 'inside a submitted week');
        self::assertFalse($guard->isOwnerlessBlocked('org-off', new DateTimeImmutable('2026-11-11 09:00:00Z')), 'a week nobody submitted');
        self::assertFalse($guard->isOwnerlessBlocked('org-other', new DateTimeImmutable('2026-11-04 09:00:00Z')), 'another scope');

        // A store that cannot search a scope fails closed.
        $blind = new PeriodLockGuard($this->createStub(TimesheetRepositoryInterface::class), true, null, null, new PeriodScopePolicy());
        self::assertTrue($blind->isOwnerlessBlocked('org-off', new DateTimeImmutable('2026-11-11 09:00:00Z')));
    }

    /** Audit ZGZ: the gate other bundles receive answers the extras itself, failing closed for a policy without them. */
    public function testTheGateForwardsTheExtrasOrFailsClosed(): void
    {
        $policy                   = new PeriodScopePolicy(active: ['org-on'], contexts: ['org:acme' => 'org-on']);
        $policy->scopes['org-on'] = new TimesheetScope('org-on', 'On');
        $gate                     = new TimesheetScopePolicyGate($policy);
        $user                     = TimeTrackUserRef::ofId(TestUser::class, '7');

        self::assertContains(TimesheetScopeActivityInterface::class, class_implements($gate), 'TaskBoard checks the extra on the service it receives');
        self::assertFalse($gate->hasTimesheets('org-off'));
        self::assertTrue($gate->hasTimesheets('org-on'));
        self::assertSame('On', $gate->scope('org-on')?->label);
        self::assertSame('org-on', $gate->scopeForContext($user, 'org:acme')?->key);

        $plain = new TimesheetScopePolicyGate(new SingleScopeProvider());
        self::assertTrue($plain->hasTimesheets('org-off'), 'fail closed');
        self::assertNull($plain->scope(''));
        self::assertNull($plain->scopeForContext($user, 'org:acme'));
    }

    public function testWithoutTheActivityExtraAnOwnerlessEntryStaysReadOnlyEverywhere(): void
    {
        foreach ([null, new FixedScopeProvider()] as $provider) {
            $guard = new PeriodLockGuard(new InMemoryTimesheetRepository(), true, null, null, $provider);
            self::assertFalse($guard->isEntryWritable($this->ownerless('org-off')));
            self::assertTrue($guard->isOwnerlessBlocked('org-off', new DateTimeImmutable('2026-11-04 09:00:00Z')));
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
