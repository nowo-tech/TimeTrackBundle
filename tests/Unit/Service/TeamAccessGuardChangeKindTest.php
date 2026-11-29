<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Access\TimeEntryEditGrant;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryIdAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Tests\Stub\StubTeamContextProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

use const PHP_INT_MAX;

/**
 * Since 2.6.0: the `edit` / `edit_billable` checks carry the change they guard, and a listener answering a correction may
 * set the correction window (entity-based event first, then the ids-only one, which starts from it).
 */
final class TeamAccessGuardChangeKindTest extends TestCase
{
    private EventDispatcher $dispatcher;

    /** @var list<array{string, string, string|null, int|null}> */
    private array $seen = [];

    private TestUser $owner;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->seen       = [];
        $this->owner      = new TestUser('7', 'ana@example.com');
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, function (TimeEntryAccessCheckEvent $event): void {
            $this->seen[] = ['entity', $event->getAction(), $event->getChange()?->value, $event->getMaxAgeDays()];
        });
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, function (TimeEntryIdAccessCheckEvent $event): void {
            $this->seen[] = ['ids', $event->getAction(), $event->getChange()?->value, $event->getMaxAgeDays()];
        });
    }

    /**
     * @return iterable<string, array{TimeEntryChangeKind}>
     */
    public static function kinds(): iterable
    {
        foreach (TimeEntryChangeKind::cases() as $kind) {
            yield $kind->value => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testEveryKindReachesBothEvents(TimeEntryChangeKind $kind): void
    {
        $grant = $this->guard()->editGrant($this->owner, $this->entry(), $kind);

        self::assertEquals(new TimeEntryEditGrant(true), $grant);
        self::assertSame([['entity', 'edit', $kind->value, null], ['ids', 'edit', $kind->value, null]], $this->seen);
        $this->seen = [];
        self::assertTrue($this->guard()->canEditEntry($this->owner, $this->entry(), $kind));
        self::assertSame([['entity', 'edit', $kind->value, null], ['ids', 'edit', $kind->value, null]], $this->seen);
    }

    public function testAGenericCheckHasNoKindAsBefore(): void
    {
        self::assertTrue($this->guard()->isEditGranted($this->owner, $this->entry()));
        self::assertTrue($this->guard()->canViewEntry($this->owner, $this->entry()));

        self::assertSame([['entity', 'edit', null, null], ['ids', 'edit', null, null], ['entity', 'view', null, null], ['ids', 'view', null, null]], $this->seen);
    }

    public function testTheBillableGrantAsksBothChecksWithTheBillableKind(): void
    {
        self::assertTrue($this->guard()->isBillableEditGranted($this->owner, $this->entry()));

        self::assertSame([['entity', 'edit', 'billable', null], ['ids', 'edit', 'billable', null], ['entity', 'edit_billable', 'billable', null], ['ids', 'edit_billable', 'billable', null]], $this->seen);
    }

    public function testAListenerSetsTheCorrectionWindowAndTheIdsListenerMayChangeIt(): void
    {
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event): void {
            if ($event->getChange() instanceof TimeEntryChangeKind) {
                $event->setMaxAgeDays(90);
            }
        }, 10);
        self::assertSame(90, $this->guard()->editGrant($this->owner, $this->entry(), TimeEntryChangeKind::Correct)->maxAgeDays);
        self::assertSame(['ids', 'edit', 'correct', 90], $this->seen[1], 'the ids-only check starts from it');

        // Only a correction carries it.
        self::assertNull($this->guard()->editGrant($this->owner, $this->entry(), TimeEntryChangeKind::Void)->maxAgeDays);

        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, static function (TimeEntryIdAccessCheckEvent $event): void {
            $event->setMaxAgeDays(0);
        }, 10);
        self::assertSame(0, $this->guard()->editGrant($this->owner, $this->entry(), TimeEntryChangeKind::Correct)->maxAgeDays, 'the last value set wins');

        // A refusal carries no window.
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, static function (TimeEntryIdAccessCheckEvent $event): void {
            $event->deny();
        });
        self::assertEquals(new TimeEntryEditGrant(false), $this->guard()->editGrant($this->owner, $this->entry(), TimeEntryChangeKind::Correct));
    }

    public function testImportedAndOwnerlessEntriesAreRefusedWithoutAnEvent(): void
    {
        $start    = new DateTimeImmutable('2026-11-10 09:00:00Z');
        $imported = TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-1', 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600));
        $nobody   = new TimeEntry(null, 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web);

        self::assertFalse($this->guard()->editGrant($this->owner, $imported, TimeEntryChangeKind::Correct)->granted);
        self::assertFalse($this->guard()->editGrant($this->owner, $nobody, TimeEntryChangeKind::Void)->granted);
        self::assertSame([], $this->seen);
    }

    /** Audit ZER-TT-I3: a listener's out-of-range window is clamped, never an error from the access check. */
    public function testTheWindowIsClamped(): void
    {
        $event = new TimeEntryAccessCheckEvent($this->owner, $this->entry(), 'edit', true, TimeEntryChangeKind::Correct);
        $event->setMaxAgeDays(3650);
        self::assertSame(3650, $event->getMaxAgeDays());
        $event->setMaxAgeDays(-1);
        self::assertSame(0, $event->getMaxAgeDays());
        $event->setMaxAgeDays(10_000);
        self::assertSame(3650, $event->getMaxAgeDays());

        $ids = new TimeEntryIdAccessCheckEvent('7', 'e', '7', null, null, 'edit', true, TimeEntryChangeKind::Correct, 9999);
        self::assertSame([3650, TimeEntryChangeKind::Correct], [$ids->getMaxAgeDays(), $ids->getChange()]);
        $ids->setMaxAgeDays(-5);
        self::assertSame(0, $ids->getMaxAgeDays());
        self::assertNull((new TimeEntryIdAccessCheckEvent('7', 'e', '7', null, null, 'edit', true))->getMaxAgeDays());

        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event): void {
            $event->setMaxAgeDays(PHP_INT_MAX);
        });
        self::assertSame(3650, $this->guard()->editGrant($this->owner, $this->entry(), TimeEntryChangeKind::Correct)->maxAgeDays);
    }

    private function guard(): TeamAccessGuard
    {
        return new TeamAccessGuard(new StubTeamContextProvider(), $this->dispatcher, ['ROLE_ADMIN'], true, true);
    }

    private function entry(): TimeEntry
    {
        return new TimeEntry($this->owner, 'task-1', 'Task', null, new DateTimeImmutable('-1 hour'), new DateTimeImmutable(), 3600, TimeEntrySource::Web);
    }
}
