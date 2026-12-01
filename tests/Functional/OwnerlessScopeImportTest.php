<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\Timesheet;
use Nowo\TimeTrackBundle\Enum\TimesheetLockReason;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Timesheet\Period;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;

/**
 * Since 2.8.0 (Beacon spec 273, TT-6): an imported entry with no owner and no person reference stays writable — here
 * removable by a re-import — in a scope without timesheets, and is kept where timesheets exist or its scope is unknown.
 * The wired guard asks the configured scope policy's TimesheetScopeActivityInterface.
 */
final class OwnerlessScopeImportTest extends FunctionalTestCase
{
    private const SOURCE = 'clickup:dir-1';

    protected static function timeTrackConfig(): array
    {
        return ['timesheets' => ['enabled' => true, 'scope_provider' => PeriodScopePolicy::class, 'approver_provider' => StubTimesheetApproverProvider::class]];
    }

    public function testOwnerlessEntriesAreLockedOnlyWhereTimesheetsExist(): void
    {
        $policy = self::getContainer()->get(PeriodScopePolicy::class);
        self::assertInstanceOf(PeriodScopePolicy::class, $policy);
        $policy->memberships = [(string) $this->user->getId() => ['org-off']];
        $policy->active      = ['org-on'];
        $policy->failing     = [];
        foreach (['off' => 'org-off', 'on' => 'org-on', 'none' => null] as $id => $scope) {
            $this->writer()->upsert($this->user, $this->data($id));
            $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = NULL, scope_key = ? WHERE external_id = ?', [$scope, $id]);
        }
        $this->clearEntityManagers();

        self::assertTrue($this->guard()->isEntryWritable($this->reload('off')));
        self::assertFalse($this->guard()->isEntryWritable($this->reload('on')));
        self::assertFalse($this->guard()->isEntryWritable($this->reload('none')));

        self::assertSame(1, $this->writer()->removeForSource(self::SOURCE), 'only the entry of the scope without timesheets');
        $this->clearEntityManagers();
        $repository = $this->repository();
        self::assertNull($repository->findByExternal(self::SOURCE, 'off'));
        self::assertInstanceOf(TimeEntry::class, $repository->findByExternal(self::SOURCE, 'on'));
        self::assertInstanceOf(TimeEntry::class, $repository->findByExternal(self::SOURCE, 'none'));
    }

    /** Audit ZGZ-L1: an organisation that turned timesheets off keeps its approved ownerless entries locked. */
    public function testApprovedOwnerlessEntriesStayLockedAfterTimesheetsAreTurnedOff(): void
    {
        $policy = self::getContainer()->get(PeriodScopePolicy::class);
        self::assertInstanceOf(PeriodScopePolicy::class, $policy);
        $policy->memberships = [(string) $this->user->getId() => ['org-off']];
        $policy->active      = ['org-off'];
        $policy->failing     = [];
        $this->writer()->upsert($this->user, $this->data('approved'));
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = NULL, scope_key = ? WHERE external_id = ?', ['org-off', 'approved']);
        $timesheet = new Timesheet($this->user, (string) $this->user->getId(), 'org-off', Period::fromKey(TimesheetPeriodKind::Week, '2026-W01'), 'UTC', new DateTimeImmutable('2026-01-10 08:00:00'));
        $timesheet->applyLock(new DateTimeImmutable('2026-01-10 08:00:00'), TimesheetLockReason::Manual);
        $this->entityManager()->persist($timesheet);
        $this->entityManager()->flush();
        $this->clearEntityManagers();

        $policy->active = [];
        self::assertFalse($this->guard()->isEntryWritable($this->reload('approved')), 'the approved week still covers it');
        self::assertSame(0, $this->writer()->removeForSource(self::SOURCE));
        self::assertInstanceOf(TimeEntry::class, $this->repository()->findByExternal(self::SOURCE, 'approved'));
    }

    private function reload(string $externalId): TimeEntry
    {
        $entry = $this->repository()->findByExternal(self::SOURCE, $externalId);
        self::assertInstanceOf(TimeEntry::class, $entry);

        return $entry;
    }

    private function repository(): DoctrineOrmTimeEntryRepository
    {
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, $repository);

        return $repository;
    }

    private function writer(): ImportedTimeEntryWriter
    {
        return new ImportedTimeEntryWriter($this->repository(), periodLockGuard: $this->guard());
    }

    private function guard(): PeriodLockGuard
    {
        $guard = self::getContainer()->get(PeriodLockGuard::class);
        self::assertInstanceOf(PeriodLockGuard::class, $guard);

        return $guard;
    }

    private function data(string $id): ImportedTimeEntryData
    {
        $start = new DateTimeImmutable('2026-01-01 10:00:00');

        return new ImportedTimeEntryData(self::SOURCE, $id, 'task-1', 'Implement login API', 'board-1', $start, $start->modify('+1 hour'), 3600, true, 'Imported');
    }
}
