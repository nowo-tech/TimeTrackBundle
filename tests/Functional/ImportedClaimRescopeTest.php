<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\Timesheet;
use Nowo\TimeTrackBundle\Enum\TimesheetLockReason;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Event\TimeEntriesMovedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryImportedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Import\ImportedEntryOwnerMismatchException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryClaim;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryOutcome;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryPerson;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Retention\FormerPersonTimeEntries;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Timesheet\Period;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeLookupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\User\UserInterface;

use function in_array;

/**
 * Since 2.11.0 (TT-CLAIM-RESCOPE, Beacon v1.201): with `timesheets.scope_mode: provider` a claim of a person's entry stored
 * under the claim's own scope (the host's import scope) moves it to the provider's key for the claimant, under the
 * claimant's lock with the entry locked, the period lock read in the target scope. Every other entry stays a mismatch.
 *
 * The races are played deterministically: the provider's `scopesFor()` runs after the plan read the entry and before the
 * lock, and commits the concurrent write there (another connection on MySQL, MariaDB and PostgreSQL, the same one on
 * SQLite, which has a single in-memory connection). On a server the lock itself is probed from another connection.
 */
final class ImportedClaimRescopeTest extends FunctionalTestCase
{
    private const SOURCE = 'clickup:dir-1';

    private const TENANT = 'tenant-1';

    /** @var list<TimeEntryImportedEvent> */
    private array $imported = [];

    /** @var list<TimeEntriesMovedEvent> */
    private array $moved = [];

    /** @var list<string> scope keys the provider's lookup knows (real tenants); the import key is not one of them */
    private array $known = ['org-a', 'org-b', 'org-c'];

    protected static function timeTrackConfig(): array
    {
        return ['timesheets' => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a']];
    }

    public function testAClaimMovesThePersonsEntryToTheProvidersScopeAndSaysFromWhere(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $writer->upsertForPerson($this->person(), $this->data('e-2', task: 'task-2', board: 'board-2'));
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a', 'org-b']];

        $result = $writer->upsertMany([[$this->claim(), $this->data('e-2', task: 'task-2', board: 'board-2')], [$this->claim(), $this->data('e-1')]]);
        self::assertSame(2, $result->updated);
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
        self::assertSame('org-b', $this->reload('e-2')->getScopeKey(), 'the provider answers per task');
        $updated = array_values(array_filter($this->imported, static fn (TimeEntryImportedEvent $event): bool => $event->getOutcome() === ImportedTimeEntryOutcome::Updated));
        self::assertCount(2, $updated);
        self::assertSame([self::TENANT, self::TENANT], [$updated[0]->getPreviousScopeKey(), $updated[1]->getPreviousScopeKey()]);
        self::assertSame((string) $this->user->getId(), $updated[0]->getUserId());

        // Once the user's, a re-sync is a plain user row: nothing re-scoped again.
        self::assertSame(ImportedTimeEntryOutcome::Unchanged, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);
        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($this->managedUser(), $this->data('e-1', seconds: 60))->outcome);
        $last = array_pop($this->imported);
        self::assertInstanceOf(TimeEntryImportedEvent::class, $last);
        self::assertSame('org-a', $last->getEntry()->getScopeKey());
        self::assertNull($last->getPreviousScopeKey());
    }

    public function testAPlainClaimInTheSameScopeSaysNoPreviousScope(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson(new ImportedTimeEntryPerson('p-1', 'Ana', 'org-a'), $this->data('e-1'));

        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert(new ImportedTimeEntryClaim($this->managedUser(), 'p-1', 'org-a'), $this->data('e-1'))->outcome);
        self::assertNull($this->imported[1]->getPreviousScopeKey());
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null, 2: string}>
     */
    public static function providerRowsThatStayAMismatch(): iterable
    {
        yield 'stored scope is not the claim\'s' => ['tenant-2', self::TENANT, 'p-1'];
        yield 'case variant of the claim\'s scope' => ['Tenant-1', self::TENANT, 'p-1'];
        yield 'trailing space variant' => [self::TENANT, self::TENANT . ' ', 'p-1'];
        yield 'no scope on the row nor the claim' => [null, null, 'p-1'];
        yield 'claim with no scope' => [self::TENANT, null, 'p-1'];
        yield 'another person\'s row' => [self::TENANT, self::TENANT, 'p-2'];
    }

    #[DataProvider('providerRowsThatStayAMismatch')]
    public function testEveryOtherRowStaysAMismatch(?string $stored, ?string $vouched, string $ref): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson(new ImportedTimeEntryPerson($ref, 'Ana', $stored), $this->data('e-1'));

        $this->assertMismatch(fn (): mixed => $writer->upsert(new ImportedTimeEntryClaim($this->managedUser(), 'p-1', $vouched), $this->data('e-1')));
        self::assertSame(ImportedTimeEntryOutcome::Mismatch, $writer->upsertMany([[new ImportedTimeEntryClaim($this->managedUser(), 'p-1', $vouched), $this->data('e-1')]], true)->results[0]->outcome);
        $this->clearEntityManagers();
        self::assertSame($stored, $this->reload('e-1')->getScopeKey());
        self::assertNull($this->reload('e-1')->getUser());
    }

    public function testAnotherUsersEntryStaysAMismatch(): void
    {
        $other = $this->createUser('other@example.com');
        $this->writer()->upsert($other, $this->data('e-1'));
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET scope_key = ?', [self::TENANT]);
        $this->clearEntityManagers();

        $this->assertMismatch(fn (): mixed => $this->writer()->upsert($this->claim(), $this->data('e-1')));
        $this->clearEntityManagers();
        self::assertSame($other->getId(), $this->ownerId($this->reload('e-1')));
    }

    public function testADeletedUsersEntryIsNeverRescoped(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET scope_key = ?', [self::TENANT]);
        $this->people()->release($this->user, 'Ana');
        $this->clearEntityManagers();
        $ref = 'user:' . $this->user->getId();

        $this->assertMismatch(fn (): mixed => $this->writer()->upsert(new ImportedTimeEntryClaim($this->managedUser(), $ref, self::TENANT), $this->data('e-1')));
        $result = $this->writer()->moveToUser(self::SOURCE, new ImportedTimeEntryClaim($this->managedUser(), $ref, self::TENANT));
        self::assertSame([0, 1, 0], [$result->moved, $result->refusedScope, $result->rescoped]);
    }

    public function testATargetScopeOutsideTheClaimantsTenantsStaysAMismatch(): void
    {
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-b']];
        $writer                      = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));

        $this->assertMismatch(fn (): mixed => $writer->upsert($this->claim(), $this->data('e-1')));
        $result = $writer->moveToUser(self::SOURCE, $this->claim());
        self::assertSame([0, 1], [$result->moved, $result->refusedScope]);
        $this->clearEntityManagers();
        self::assertSame(self::TENANT, $this->reload('e-1')->getScopeKey());
    }

    public function testAnUnusableProviderKeyIsRefusedBeforeAnythingIsWritten(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $this->scopes()->taskScopes = ['task-1' => "org-a\u{200B}"];

        $result = $writer->moveToUser(self::SOURCE, $this->claim());
        self::assertSame([0, 1], [$result->moved, $result->refusedScope]);
        $this->clearEntityManagers();
        self::assertSame(self::TENANT, $this->reload('e-1')->getScopeKey());
    }

    public function testTheTargetPeriodLockKeepsTheEntryWhereItIs(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        // A lock of the import scope is not the claimant's period: only the target scope counts for them.
        $this->lockWeek(self::TENANT);
        $this->clearEntityManagers();
        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);

        $writer->upsertForPerson($this->person(), $this->data('e-2'));
        $this->lockWeek('org-a');
        $this->clearEntityManagers();
        self::assertSame(ImportedTimeEntryOutcome::Locked, $writer->upsert($this->claim(), $this->data('e-2'))->outcome);
        $result = $writer->moveToUser(self::SOURCE, $this->claim());
        self::assertSame([0, 1, 0, 0], [$result->moved, $result->keptLocked, $result->refusedScope, $result->rescoped]);
        $this->clearEntityManagers();
        $entry = $this->reload('e-2');
        self::assertNull($entry->getUser());
        self::assertSame(self::TENANT, $entry->getScopeKey());
    }

    public function testMoveToUserRescopesThePersonsEntriesAndCountsThem(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $writer->upsertForPerson($this->person(), $this->data('e-2', task: 'task-2', board: 'board-2'));
        $writer->upsertForPerson(new ImportedTimeEntryPerson('p-1', 'Ana', 'org-a'), $this->data('e-3', task: 'task-3'));
        $writer->upsertForPerson(new ImportedTimeEntryPerson('p-1', 'Ana', 'tenant-2'), $this->data('e-4'));
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a', 'org-b']];

        $result = $writer->moveToUser(self::SOURCE, $this->claim());
        self::assertSame([3, 0, 1, 2, 3 * 3600], [$result->moved, $result->keptLocked, $result->refusedScope, $result->rescoped, $result->secondsMoved]);
        self::assertSame([3, 2], [$this->moved[0]->getMovedCount(), $this->moved[0]->getRescopedCount()]);
        $this->clearEntityManagers();
        self::assertSame(['org-a', 'org-b', 'org-a', 'tenant-2'], array_map(fn (string $id): ?string => $this->reload($id)->getScopeKey(), ['e-1', 'e-2', 'e-3', 'e-4']));
        self::assertSame([$this->user->getId(), $this->user->getId(), $this->user->getId(), null], array_map(fn (string $id): ?int => $this->ownerId($this->reload($id)), ['e-1', 'e-2', 'e-3', 'e-4']));
        self::assertNull($this->reload('e-1')->getPersonRef());
        self::assertNull($this->reload('e-1')->getPersonName());
    }

    public function testMoveBetweenUsersNeverRescopesAndAReleaseNeedsTheFormerUsersProviderKey(): void
    {
        $other  = $this->createUser('other@example.com');
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        self::assertSame(1, $writer->moveToUser(self::SOURCE, $this->claim())->rescoped);
        $this->scopes()->memberships[(string) $other->getId()] = ['org-b'];
        $this->scopes()->taskScopes                            = ['task-1' => 'org-b'];

        $between = $writer->moveBetweenUsers(self::SOURCE, $this->managedUser(), $this->managedOther($other), 'org-a');
        self::assertSame([0, 1, 0], [$between->moved, $between->refusedScope, $between->rescoped]);
        // The provider now keys the task elsewhere for the user: the row's scope is not the bundle's key, so it stays.
        $toPerson = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([0, 1, 0], [$toPerson->moved, $toPerson->refusedScope, $toPerson->rescoped]);
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
    }

    public function testARoundTripClaimReleaseClaimFollowsTheScopes(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $writer->upsertForPerson($this->person(), $this->data('e-2', task: 'task-2', board: 'board-2'));
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a', 'org-b']];
        self::assertSame(2, $writer->moveToUser(self::SOURCE, $this->claim())->rescoped);

        // Unmapped: back under the person, in the scope the host passes (who may list it), not the user's keys.
        $released = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([2, 0, 0, 2], [$released->moved, $released->keptLocked, $released->refusedScope, $released->rescoped]);
        self::assertSame([['from' => 'org-a', 'to' => self::TENANT, 'count' => 1], ['from' => 'org-b', 'to' => self::TENANT, 'count' => 1]], $released->rescopedScopes);
        $event = $this->moved[1];
        self::assertSame([2, $released->rescopedScopes], [$event->getRescopedCount(), $event->getRescopedScopes()]);
        $this->clearEntityManagers();
        foreach (['e-1', 'e-2'] as $id) {
            $entry = $this->reload($id);
            self::assertNull($entry->getUser());
            self::assertSame(['p-1', 'Ana', self::TENANT], [$entry->getPersonRef(), $entry->getPersonName(), $entry->getScopeKey()]);
        }

        // Mapped again: the claim re-scopes once more.
        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
        self::assertSame($this->user->getId(), $this->ownerId($this->reload('e-1')));
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null, 2: string|null}>
     */
    public static function providerReleasesThatStayRefused(): iterable
    {
        // [stored scope, provider key for the former user, person scope passed]
        yield 'stored scope is not the provider\'s key' => ['org-a', 'org-b', self::TENANT];
        yield 'case variant of the provider\'s key' => ['Org-a', 'org-a', self::TENANT];
        yield 'no scope on the row' => [null, 'org-a', self::TENANT];
        yield 'no scope for the person' => ['org-a', 'org-a', null];
        yield 'unusable stored key' => ["org-a\u{200B}", "org-a\u{200B}", self::TENANT];
    }

    #[DataProvider('providerReleasesThatStayRefused')]
    public function testEveryOtherReleaseStaysRefused(?string $stored, ?string $providerKey, ?string $personScope): void
    {
        $writer = $this->writer();
        $writer->upsert($this->managedUser(), $this->data('e-1'));
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET scope_key = ?', [$stored]);
        $this->clearEntityManagers();
        $this->scopes()->taskScopes = ['task-1' => (string) $providerKey];

        $result = $writer->moveToPerson(self::SOURCE, $this->managedUser(), new ImportedTimeEntryPerson('p-1', 'Ana', $personScope));
        self::assertSame([0, 1, 0], [$result->moved, $result->refusedScope, $result->rescoped]);
        $this->clearEntityManagers();
        self::assertSame($this->user->getId(), $this->ownerId($this->reload('e-1')));
        self::assertSame($stored, $this->reload('e-1')->getScopeKey());
    }

    public function testAReleaseNeverTakesAnotherUsersRowsAndNeedsTheWiring(): void
    {
        $other = $this->createUser('other@example.com');
        $this->writer()->upsert($this->managedOther($other), $this->data('e-1'));
        $this->writer()->upsert($this->managedUser(), $this->data('e-2'));

        $plain = new ImportedTimeEntryWriter($this->repository(), periodLockGuard: $this->guard(), scopeProvider: $this->scopes());
        $off   = $plain->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([0, 1, 0], [$off->moved, $off->refusedScope, $off->rescoped], 'without the wiring: the 2.10 rule');

        $result = $this->writer()->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([1, 1], [$result->moved, $result->rescoped], 'only the former user\'s row');
        $this->clearEntityManagers();
        self::assertSame($other->getId(), $this->ownerId($this->reload('e-1')));
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
    }

    public function testAReleaseIsKeptByTheFormerUsersLockAndTheTargetFollowsThePersonRowRule(): void
    {
        $writer = $this->writer();
        $writer->upsert($this->managedUser(), $this->data('e-1'));
        $writer->upsert($this->managedUser(), $this->data('e-2'));
        $this->lockWeek('org-a');
        $this->clearEntityManagers();
        $source = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([0, 2, 0], [$source->moved, $source->keptLocked, $source->rescoped], 'the stored scope: the former user\'s period');

        // The target is a person's row: a person has no timesheet, so a lock of the former user there does not keep it.
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM time_track_timesheets');
        $this->lockWeek(self::TENANT);
        $this->clearEntityManagers();
        $target = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person(), ['e-1']);
        self::assertSame([1, 0, 1], [$target->moved, $target->keptLocked, $target->rescoped]);
        $this->clearEntityManagers();
        self::assertSame([self::TENANT, 'org-a'], [$this->reload('e-1')->getScopeKey(), $this->reload('e-2')->getScopeKey()]);
    }

    /**
     * @return iterable<string, array{0: list<string>|null, 1: list<string>}>
     */
    public static function providerAllowedTargetsThatStayAMismatch(): iterable
    {
        // [allowed targets in the claim, the claimant's scopesFor()]
        yield 'no list' => [null, ['org-a']];
        yield 'empty list' => [[], ['org-a']];
        yield 'target not in the list' => [['org-b'], ['org-a', 'org-b']];
        yield 'case variant in the list' => [['Org-a'], ['org-a']];
        yield 'in the list, not among scopesFor()' => [['org-a'], ['org-b']];
    }

    /**
     * @param list<string>|null $allowed
     * @param list<string> $memberships
     */
    #[DataProvider('providerAllowedTargetsThatStayAMismatch')]
    public function testAClaimRescopesOnlyIntoAnAllowedTargetOfTheClaimant(?array $allowed, array $memberships): void
    {
        $this->scopes()->memberships = [(string) $this->user->getId() => $memberships];
        $writer                      = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $claim = new ImportedTimeEntryClaim($this->managedUser(), 'p-1', self::TENANT, $allowed);

        $this->assertMismatch(fn (): mixed => $writer->upsert($claim, $this->data('e-1')));
        $result = $writer->moveToUser(self::SOURCE, $claim);
        self::assertSame([0, 1, 0], [$result->moved, $result->refusedScope, $result->rescoped]);
        $this->clearEntityManagers();
        self::assertSame(self::TENANT, $this->reload('e-1')->getScopeKey());
    }

    public function testMoveToUserTakesTheAllowedTargetsAsAParameterFirst(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $writer->upsertForPerson($this->person(), $this->data('e-2'));
        $bare = new ImportedTimeEntryClaim($this->managedUser(), 'p-1', self::TENANT);

        self::assertSame(0, $writer->moveToUser(self::SOURCE, $bare)->rescoped);
        self::assertSame(0, $writer->moveToUser(self::SOURCE, $this->claim(), allowedTargetScopes: [])->rescoped, 'an empty parameter wins: no re-scope');
        self::assertSame(1, $writer->moveToUser(self::SOURCE, $bare, ['e-1'], allowedTargetScopes: ['org-a'])->rescoped);
    }

    public function testANonMemberLandsOnlyInAPersonalKeyTheHostAllowsAndGoesBackToTheBoardTenant(): void
    {
        $personal                    = 'user-' . $this->user->getId();
        $this->scopes()->memberships = [(string) $this->user->getId() => [$personal]];
        $this->scopes()->taskScopes  = ['task-1' => $personal];
        $this->known[]               = $personal;
        $writer                      = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));

        // The provider keys a non-member to their personal fallback: without the host's leave, the hours stay in the tenant.
        $this->assertMismatch(fn (): mixed => $writer->upsert($this->claim(), $this->data('e-1')));
        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert(new ImportedTimeEntryClaim($this->managedUser(), 'p-1', self::TENANT, [$personal]), $this->data('e-1'))->outcome);
        $this->clearEntityManagers();
        self::assertSame($personal, $this->reload('e-1')->getScopeKey());

        $released = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([['from' => $personal, 'to' => self::TENANT, 'count' => 1]], $released->rescopedScopes);
        $this->clearEntityManagers();
        self::assertSame(self::TENANT, $this->reload('e-1')->getScopeKey(), 'byte for byte the import scope');
    }

    public function testAKnownStoredScopeKeepsThe210RuleForTheClaimant(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson(new ImportedTimeEntryPerson('p-1', 'Ana', 'org-c'), $this->data('e-1'));
        $claim = new ImportedTimeEntryClaim($this->managedUser(), 'p-1', 'org-c', ['org-a']);

        // org-c is a real tenant the claimant is not in: its hours do not leave it.
        $this->assertMismatch(fn (): mixed => $writer->upsert($claim, $this->data('e-1')));
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a', 'org-c']];
        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($claim, $this->data('e-1'))->outcome);
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
    }

    public function testAReleaseNeverGoesIntoAKnownScopeNorFromAScopeOutsideTheFormerUsersTenants(): void
    {
        $writer = $this->writer();
        $writer->upsert($this->managedUser(), $this->data('e-1'));

        $known = $writer->moveToPerson(self::SOURCE, $this->managedUser(), new ImportedTimeEntryPerson('p-1', 'Ana', 'org-c'));
        self::assertSame([0, 1, 0], [$known->moved, $known->refusedScope, $known->rescoped], 'a real tenant is never a release target');

        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-b']];
        $outside                     = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        self::assertSame([0, 1, 0], [$outside->moved, $outside->refusedScope, $outside->rescoped], 'the stored key is not one of the user\'s tenants');

        $plain                       = new ImportedTimeEntryWriter($this->repository(), periodLockGuard: $this->guard(), scopeProvider: $this->scopes(), rescopeClaimedPeople: true);
        $this->scopes()->memberships = [(string) $this->user->getId() => ['org-a']];
        self::assertSame(0, $plain->moveToPerson(self::SOURCE, $this->managedUser(), $this->person())->rescoped, 'no lookup: no release re-scope');
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
    }

    public function testAReleaseHoldsTheRowSoAConcurrentClaimOrMoveWaits(): void
    {
        $this->writer()->upsert($this->managedUser(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $held  = [];

        $writer = $this->hookedWriter(static function (): void {
        }, function () use ($probe, $id, &$held): void {
            $held[] = $this->lockedElsewhere($probe, $id);
        });
        try {
            $result = $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person());
        } finally {
            $this->close($probe);
        }
        self::assertSame([1, 1], [$result->moved, $result->rescoped]);
        self::assertSame($this->isSqlite() ? [false] : [true], $held, 'the row is locked (FOR UPDATE) while the release decides');
    }

    public function testAClaimCommittedBeforeAReleaseLeavesItNothingAndViceVersa(): void
    {
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        $writer->upsert($this->claim(), $this->data('e-1'));
        // Another user's claim took it meanwhile (raw, as another process): the release of the first user finds nothing.
        $other = $this->createUser('other@example.com');
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = ?', [$other->getId()]);
        $this->clearEntityManagers();
        self::assertSame(0, $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person())->moved);

        // Released first: a claim of the former user finds the person's row and re-scopes it again.
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = ?', [$this->user->getId()]);
        $this->clearEntityManagers();
        self::assertSame(1, $writer->moveToPerson(self::SOURCE, $this->managedUser(), $this->person())->rescoped);
        self::assertSame(1, $writer->moveToUser(self::SOURCE, $this->claim())->rescoped);
    }

    public function testWithoutTheBundleWiringAClaimKeepsTheRuleOf210(): void
    {
        $repository = $this->repository();
        $guard      = $this->guard();
        $writer     = new ImportedTimeEntryWriter($repository, periodLockGuard: $guard, scopeProvider: $this->scopes());
        $writer->upsertForPerson($this->person(), $this->data('e-1'));

        $this->assertMismatch(fn (): mixed => $writer->upsert($this->claim(), $this->data('e-1')));
        $result = $writer->moveToUser(self::SOURCE, $this->claim());
        self::assertSame([0, 1, 0], [$result->moved, $result->refusedScope, $result->rescoped]);
    }

    public function testWithTimesheetsOffARescopingClaimStillRunsUnderTheOwnersLock(): void
    {
        $writer = new ImportedTimeEntryWriter($this->repository(), scopeProvider: $this->scopes(), rescopeClaimedPeople: true);
        $writer->upsertForPerson($this->person(), $this->data('e-1'));
        self::assertSame(ImportedTimeEntryOutcome::Created, $writer->upsert($this->managedUser(), $this->data('e-2'))->outcome, 'a batch with no claim');

        self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);
        $this->clearEntityManagers();
        self::assertSame('org-a', $this->reload('e-1')->getScopeKey());
    }

    public function testClaimVersusClaimTheLaterOneSeesTheWinnerUnderTheLock(): void
    {
        $other = $this->createUser('other@example.com');
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $calls = 0;

        $writer = $this->hookedWriter(function () use ($probe, $other, $id, &$calls): void {
            if (++$calls === 1) {
                // Another claim commits first: the entry is the other user's, in their provider key.
                $this->commit($probe, 'UPDATE time_track_entries SET user_id = ?, person_ref = NULL, person_name_snapshot = NULL, scope_key = ? WHERE id = ?', [$other->getId(), 'org-b', $id]);
            }
        });
        try {
            $result = $writer->upsertMany([[$this->claim(), $this->data('e-1')]], true);
        } finally {
            $this->close($probe);
        }

        self::assertSame(ImportedTimeEntryOutcome::Mismatch, $result->results[0]->outcome);
        self::assertSame(1, $calls, 'judged again under the lock: another owner, refused before the tenants are asked');
        $this->clearEntityManagers();
        $entry = $this->reload('e-1');
        self::assertSame($other->getId(), $this->ownerId($entry), 'the winner keeps it');
        self::assertSame('org-b', $entry->getScopeKey(), 'with its own scope: never mixed');
    }

    public function testTheEntryIsLockedWhileTheClaimIsJudgedAgain(): void
    {
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $held  = [];
        $calls = 0;

        $writer = $this->hookedWriter(function () use ($probe, $id, &$held, &$calls): void {
            if (++$calls === 2) {
                $held[] = $this->lockedElsewhere($probe, $id);
            }
        });
        try {
            self::assertSame(ImportedTimeEntryOutcome::Updated, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);
            self::assertSame($this->isSqlite() ? [false] : [true], $held, 'the entry is locked (FOR UPDATE) when judged again');
            self::assertFalse($this->lockedElsewhere($probe, $id), 'and free once committed');
        } finally {
            $this->close($probe);
        }
    }

    public function testClaimVersusMoveAMoveCommittedFirstWins(): void
    {
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $calls = 0;

        $writer = $this->hookedWriter(function () use ($probe, $id, &$calls): void {
            if (++$calls === 1) {
                // A move to another person commits between the plan's read and the lock.
                $this->commit($probe, 'UPDATE time_track_entries SET person_ref = ?, person_name_snapshot = ? WHERE id = ?', ['p-2', 'Ben', $id]);
            }
        });
        try {
            // Per-row outcome: the unit commits (on SQLite the "concurrent" write lives in that same unit).
            self::assertSame(ImportedTimeEntryOutcome::Mismatch, $writer->upsertMany([[$this->claim(), $this->data('e-1')]], true)->results[0]->outcome);
        } finally {
            $this->close($probe);
        }
        $this->clearEntityManagers();
        $entry = $this->reload('e-1');
        self::assertSame('p-2', $entry->getPersonRef());
        self::assertSame(self::TENANT, $entry->getScopeKey());

        // The other order: a claim committed first leaves nothing for the move of the person.
        $writer = $this->writer();
        $writer->upsertForPerson($this->person(), $this->data('e-2'));
        $writer->upsert($this->claim(), $this->data('e-2'));
        self::assertSame(0, $writer->moveToUser(self::SOURCE, new ImportedTimeEntryClaim($this->managedUser(), 'p-1', self::TENANT))->moved);
    }

    public function testARaceLostWithoutSkipMismatchesRefusesTheWholeBatch(): void
    {
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $calls = 0;

        $writer = $this->hookedWriter(function () use ($probe, $id, &$calls): void {
            if (++$calls === 1) {
                $this->commit($probe, 'UPDATE time_track_entries SET person_ref = ? WHERE id = ?', ['p-2', $id]);
            }
        });
        try {
            $this->assertMismatch(fn (): mixed => $writer->upsertMany([[$this->claim(), $this->data('e-1')], [$this->managedUser(), $this->data('e-2')]]));
        } finally {
            $this->close($probe);
        }
        $this->clearEntityManagers();
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-2'), 'nothing of the batch written');
    }

    public function testClaimVersusRemovalAGoneEntryIsCreatedForTheClaimant(): void
    {
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $id    = $this->reload('e-1')->getId();
        $probe = $this->otherConnection();
        $calls = 0;

        $writer = $this->hookedWriter(function () use ($probe, $id, &$calls): void {
            if (++$calls === 1) {
                $this->commit($probe, 'DELETE FROM time_track_entries WHERE id = ?', [$id]);
            }
        });
        try {
            self::assertSame(ImportedTimeEntryOutcome::Created, $writer->upsert($this->claim(), $this->data('e-1'))->outcome);
        } finally {
            $this->close($probe);
        }
        $this->clearEntityManagers();
        $entry = $this->reload('e-1');
        self::assertSame($this->user->getId(), $this->ownerId($entry));
        self::assertSame('org-a', $entry->getScopeKey());
    }

    public function testClaimVersusPeriodLockALockCommittedWhileTheClaimPlansIsSeen(): void
    {
        $this->writer()->upsertForPerson($this->person(), $this->data('e-1'));
        $em        = $this->entityManager();
        $timesheet = new Timesheet($this->user, (string) $this->user->getId(), 'org-a', Period::fromKey(TimesheetPeriodKind::Week, '2026-W01'), 'UTC', new DateTimeImmutable('2026-01-10 08:00:00'));
        $em->persist($timesheet);
        $em->flush();
        $sheet = $timesheet->getId();
        $this->clearEntityManagers();
        $probe  = $this->otherConnection();
        $calls  = 0;
        $waited = false;
        $userId = $this->user->getId();

        $writer = $this->hookedWriter(function () use ($probe, $sheet, $userId, &$calls, &$waited): void {
            if (++$calls !== 1) {
                return;
            }
            if ($this->isSqlite()) {
                // One connection: the lock is written inside the claim's unit, as if it had committed first.
                $this->commit($probe, 'UPDATE time_track_timesheets SET locked_at = ?, lock_reason = ? WHERE id = ?', ['2026-01-10 09:00:00', 'manual', $sheet]);

                return;
            }
            // A lock of the claimant's period takes the owner's row first: the claim holds it, so the lock waits.
            $probe->beginTransaction();
            try {
                $probe->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE NOWAIT', [$userId]);
            } catch (DbalException) {
                $waited = true;
            } finally {
                $probe->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            }
        });
        try {
            $outcome = $writer->upsert($this->claim(), $this->data('e-1'))->outcome;
        } finally {
            $this->close($probe);
        }
        $this->clearEntityManagers();
        $entry = $this->reload('e-1');
        if ($this->isSqlite()) {
            self::assertSame(ImportedTimeEntryOutcome::Locked, $outcome, 'a lock committed before the check is seen');
            self::assertNull($entry->getUser());
            self::assertSame(self::TENANT, $entry->getScopeKey());

            return;
        }
        self::assertTrue($waited, 'the period lock waits for the claim (owner lock held)');
        self::assertSame(ImportedTimeEntryOutcome::Updated, $outcome);
        self::assertSame('org-a', $entry->getScopeKey());
    }

    private function hookedWriter(Closure $onScopesFor, ?Closure $onTask = null): ImportedTimeEntryWriter
    {
        return new ImportedTimeEntryWriter($this->repository(), periodLockGuard: $this->guard(), scopeProvider: $this->provider($onScopesFor, $onTask), rescopeClaimedPeople: true);
    }

    /**
     * The fixed provider with the policy's lookup ({@see self::$known} are real scopes) and optional hooks.
     */
    private function provider(?Closure $onScopesFor = null, ?Closure $onTask = null): TimesheetScopeProviderInterface
    {
        $known = fn (): array => $this->known;

        return new class($this->scopes(), $known, $onScopesFor, $onTask) implements TimesheetScopeProviderInterface, TimesheetScopeLookupInterface {
            public function __construct(private readonly FixedScopeProvider $fixed, private readonly Closure $known, private readonly ?Closure $hook, private readonly ?Closure $onTask)
            {
            }

            public function scopesFor(UserInterface $user): array
            {
                if ($this->hook instanceof Closure) {
                    ($this->hook)();
                }

                return $this->fixed->scopesFor($user);
            }

            public function scopeKeyForTask(UserInterface $user, string $taskId, ?string $boardId): string
            {
                if ($this->onTask instanceof Closure) {
                    ($this->onTask)();
                }

                return $this->fixed->scopeKeyForTask($user, $taskId, $boardId);
            }

            public function scopeKeysForEntries(array $entries): array
            {
                return $this->fixed->scopeKeysForEntries($entries);
            }

            public function scope(string $scopeKey): ?TimesheetScope
            {
                return in_array($scopeKey, ($this->known)(), true) ? new TimesheetScope($scopeKey, $scopeKey) : null;
            }
        };
    }

    private function isSqlite(): bool
    {
        return $this->bundleEntityManager()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /** Another connection on a server; on SQLite (one in-memory database) the bundle's own connection. */
    private function otherConnection(): Connection
    {
        $own = $this->bundleEntityManager()->getConnection();
        if ($this->isSqlite()) {
            return $own;
        }
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse(FunctionalKernel::databaseUrl());
        $other  = DriverManager::getConnection($params);
        if ($other->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        } elseif ($other->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $other->executeStatement("SET lock_timeout = '1s'");
        }

        return $other;
    }

    /**
     * @param list<int|string|null> $params
     */
    private function commit(Connection $connection, string $sql, array $params): void
    {
        $connection->executeStatement($sql, $params);
    }

    private function close(Connection $connection): void
    {
        if (!$this->isSqlite()) {
            $connection->close();
        }
    }

    /** Whether another transaction holds the entry's row lock (`FOR UPDATE NOWAIT` fails); false on SQLite. */
    private function lockedElsewhere(Connection $probe, string $id): bool
    {
        if ($this->isSqlite()) {
            return false;
        }
        $probe->beginTransaction();
        try {
            $probe->fetchOne('SELECT id FROM time_track_entries WHERE id = ? FOR UPDATE NOWAIT', [$id]);

            return false;
        } catch (DbalException) {
            return true;
        } finally {
            $probe->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
        }
    }

    private function assertMismatch(callable $call): void
    {
        try {
            $call();
            self::fail('Expected a mismatch.');
        } catch (ImportedEntryOwnerMismatchException) {
            $this->addToAssertionCount(1);
        }
    }

    private function writer(): ImportedTimeEntryWriter
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_IMPORTED, function (TimeEntryImportedEvent $event): void {
            $this->imported[] = $event;
        });
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRIES_MOVED, function (TimeEntriesMovedEvent $event): void {
            $this->moved[] = $event;
        });

        return new ImportedTimeEntryWriter($this->repository(), $dispatcher, periodLockGuard: $this->guard(), scopeProvider: $this->provider(), rescopeClaimedPeople: true);
    }

    private function repository(): DoctrineOrmTimeEntryRepository
    {
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, $repository);

        return $repository;
    }

    private function guard(): PeriodLockGuard
    {
        $guard = self::getContainer()->get(PeriodLockGuard::class);
        self::assertInstanceOf(PeriodLockGuard::class, $guard);

        return $guard;
    }

    private function scopes(): FixedScopeProvider
    {
        $scopes = self::getContainer()->get(FixedScopeProvider::class);
        self::assertInstanceOf(FixedScopeProvider::class, $scopes);

        return $scopes;
    }

    private function people(): FormerPersonTimeEntries
    {
        $people = self::getContainer()->get(FormerPersonTimeEntries::class);
        self::assertInstanceOf(FormerPersonTimeEntries::class, $people);

        return $people;
    }

    private function person(): ImportedTimeEntryPerson
    {
        return new ImportedTimeEntryPerson('p-1', 'Ana', self::TENANT);
    }

    private function claim(): ImportedTimeEntryClaim
    {
        return new ImportedTimeEntryClaim($this->managedUser(), 'p-1', self::TENANT, ['org-a', 'org-b']);
    }

    private function managedUser(): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }

    private function managedOther(AppUser $other): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $other->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }

    private function lockWeek(string $scope): void
    {
        $em        = $this->entityManager();
        $timesheet = new Timesheet($this->managedUser(), (string) $this->user->getId(), $scope, Period::fromKey(TimesheetPeriodKind::Week, '2026-W01'), 'UTC', new DateTimeImmutable('2026-01-10 08:00:00'));
        $timesheet->applyLock(new DateTimeImmutable('2026-01-10 08:00:00'), TimesheetLockReason::Manual);
        $em->persist($timesheet);
        $em->flush();
    }

    private function ownerId(TimeEntry $entry): ?int
    {
        $owner = $entry->getUser();

        return $owner instanceof AppUser ? $owner->getId() : null;
    }

    private function reload(string $externalId): TimeEntry
    {
        $entry = $this->repository()->findByExternal(self::SOURCE, $externalId);
        self::assertInstanceOf(TimeEntry::class, $entry);

        return $entry;
    }

    private function data(string $id, int $seconds = 3600, string $task = 'task-1', string $board = 'board-1'): ImportedTimeEntryData
    {
        $start = new DateTimeImmutable('2026-01-01 10:00:00');

        return new ImportedTimeEntryData(self::SOURCE, $id, $task, 'Task', $board, $start, $start->modify('+1 hour'), $seconds);
    }
}
