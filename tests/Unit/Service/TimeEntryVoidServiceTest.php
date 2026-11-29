<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\EntryRevisionKind;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryIdAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\TimeEntryVoidRefusedException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryHistory;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Tests\Stub\StubTeamContextProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\FindableInMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryActiveTimerRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function count;
use function str_repeat;

/**
 * Since 2.5.0: the void service's own branches (the client API paths are in EntryVoidCorrectClientApiTest), the change
 * set, the revision row, the history guard and the correction's 2.5 options.
 */
final class TimeEntryVoidServiceTest extends TestCase
{
    private TestUser $owner;

    private FindableInMemoryTimeEntryRepository $entries;

    private EventDispatcher $dispatcher;

    private RecordingLogger $logger;

    /** @var list<TimeEntryRevision> */
    private array $revisionRows = [];

    private ?InMemoryActiveTimerRepository $timers = null;

    protected function setUp(): void
    {
        $this->owner        = new TestUser('7', 'ana@example.com');
        $this->entries      = new FindableInMemoryTimeEntryRepository();
        $this->dispatcher   = new EventDispatcher();
        $this->logger       = new RecordingLogger();
        $this->revisionRows = [];
        $this->timers       = null;
    }

    public function testTheHostPathVoidsWithACorrelationIdAndSkipsTheOverlapOfAServiceAccount(): void
    {
        $entry = $this->entry();
        /** @var list<TimeEntryVoidedEvent> $events */
        $events = [];
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_VOIDED, static function (TimeEntryVoidedEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $correlation = new class implements CorrelationIdProviderInterface {
            public function current(): CorrelationId
            {
                return new CorrelationId('req-42');
            }

            public function currentOrGenerate(): CorrelationId
            {
                return new CorrelationId('req-42');
            }
        };
        $service = $this->service(correlation: $correlation, serviceAccount: true);

        $service->void(new TestUser('1', 'admin@example.com', ['ROLE_ADMIN']), $entry, EntryChangeChannel::Mcp, ' agent cleanup ');
        self::assertTrue($entry->isVoided());
        self::assertSame(['1', 'agent cleanup'], [$entry->getVoidedBy(), $entry->getVoidReason()]);
        self::assertSame([EntryRevisionKind::Voided, 'req-42', EntryChangeChannel::Mcp, '1'], [$this->revisionRows[0]->getKind(), $this->revisionRows[0]->getCorrelationId(), $this->revisionRows[0]->getChannel(), $this->revisionRows[0]->getActorRef()]);
        self::assertSame(['req-42', 'mcp', '1', '7'], [$events[0]->correlationId, $events[0]->channel, $events[0]->actorId, $events[0]->ownerId]);

        // A service account's entries may overlap: unvoiding never asks.
        $this->timers()->save(new ActiveTimer($this->owner, 'task-2', 'T', null, ClientType::Desktop, null, new DateTimeImmutable('2026-11-10 08:00:00Z')));
        $service->unvoid($this->owner, $entry, EntryChangeChannel::Cli);
        self::assertFalse($entry->isVoided());
        self::assertSame([1, 2], [$this->revisionRows[0]->getSeq(), $this->revisionRows[1]->getSeq()]);
    }

    public function testRefusalsOfTheHostPath(): void
    {
        $imported = TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-1', 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, true));
        $this->expectRefusal(TimeEntryVoidRefusedException::READ_ONLY, fn (): TimeEntry => $this->service()->void($this->owner, $imported));
        $ownerless = new TimeEntry(null, 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, TimeEntrySource::Web);
        $this->expectRefusal(TimeEntryVoidRefusedException::ANONYMISED, fn (): TimeEntry => $this->service()->void($this->owner, $ownerless));
        $entry = $this->entry();
        $this->expectRefusal(TimeEntryVoidRefusedException::FORBIDDEN, fn (): TimeEntry => $this->service()->void(new TestUser('8', 'bob@example.com'), $entry));
        self::assertContains('TimeTrack entry void refused.', $this->logger->messages());

        // Re-read under the lock: gone, or moved to another owner, meanwhile; an import replaced it.
        $this->entries->meanwhile = static fn (): ?TimeEntry => null;
        $this->expectRefusal(TimeEntryVoidRefusedException::NOT_FOUND, fn (): TimeEntry => $this->service()->void($this->owner, $entry));
        $this->entries->meanwhile = fn (TimeEntry $row): TimeEntry => TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-9', 'task-1', 'T', null, $row->getStartedAt(), $row->getEndedAt(), 3600));
        $this->expectRefusal(TimeEntryVoidRefusedException::READ_ONLY, fn (): TimeEntry => $this->service()->void($this->owner, $entry));
        $this->entries->meanwhile = null;

        // A store that cannot lock entries cannot void them.
        $plain = new InMemoryTimeEntryRepository();
        $plain->save($entry);
        $service = new TimeEntryVoidService($plain, $this->timers(), $this->revisions(), $this->guard());
        $this->expectRefusal(TimeEntryVoidRefusedException::NOT_FOUND, fn (): TimeEntry => $service->void($this->owner, $entry));

        $this->expectException(InvalidArgumentException::class);
        $this->service()->void($this->owner, $entry, EntryChangeChannel::Web, str_repeat('r', 256));
    }

    public function testAFailingListenerIsLoggedAndTheReasonRules(): void
    {
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_VOIDED, static function (): never {
            throw new RuntimeException('listener down');
        });
        $entry = $this->entry();
        // Without a dispatcher, a lock guard or a logger it still voids.
        (new TimeEntryVoidService($this->entries, $this->timers(), $this->revisions(), $this->guard()))->void($this->owner, $entry);
        $entry->unvoid();
        $this->service()->void($this->owner, $entry);
        self::assertContains('TimeTrack entry void listener failed.', $this->logger->messages());
        self::assertNotContains('listener down', $this->logger->contextValues());

        self::assertTrue(TimeEntryVoidService::isValidReason(null));
        self::assertTrue(TimeEntryVoidService::isValidReason(str_repeat('r', 255) . "\n"));
        self::assertFalse(TimeEntryVoidService::isValidReason(42));
        self::assertNull(TimeEntryVoidService::cleanReason("  \t "));
        self::assertNull(TimeEntryVoidService::cleanReason(null));
        self::assertSame([404, 403, 409], [(new TimeEntryVoidRefusedException('not_found'))->httpStatus(), (new TimeEntryVoidRefusedException('forbidden'))->httpStatus(), (new TimeEntryVoidRefusedException('overlap'))->httpStatus()]);
    }

    public function testTheEntityGuardsItsMarks(): void
    {
        $entry = $this->entry();
        try {
            $entry->unvoid();
            self::fail('unvoid of a counting entry');
        } catch (LogicException) {
        }
        $entry->void(new DateTimeImmutable(), '7', null);
        $this->expectException(LogicException::class);
        $entry->void(new DateTimeImmutable(), '7', null);
    }

    public function testTheChangeSetTheRevisionAndTheChannels(): void
    {
        $entry  = $this->entry();
        $before = TimeEntryRecord::fromEntry($entry);
        $entry->describe(str_repeat('d', 501));
        $after = TimeEntryRecord::fromEntry($entry);
        self::assertSame(['description' => ['from' => null, 'to' => ['length' => 501]]], EntryChangeSet::between($before, $after));
        self::assertSame(['voided' => ['from' => true, 'to' => false]], EntryChangeSet::voided(false));

        $revision = new TimeEntryRevision($entry, 3, EntryRevisionKind::Corrected, ['note' => ['from' => 'a', 'to' => 'b']], null, EntryChangeChannel::System, new DateTimeImmutable('2026-11-12 10:00:00Z'));
        self::assertSame([$entry, 3, ['note' => ['from' => 'a', 'to' => 'b']], null, false, null, null], [$revision->getEntry(), $revision->getSeq(), $revision->getChanges(), $revision->getActorRef(), $revision->isActorErased(), $revision->getReason(), $revision->getCorrelationId()]);
        self::assertSame('2026-11-12', $revision->getOccurredAt()->format('Y-m-d'));
        self::assertNotSame('', $revision->getId());
        self::assertSame(['corrected', 'system'], [$revision->toArray()['kind'], $revision->toArray()['channel']]);

        self::assertSame([EntryChangeChannel::Desktop, EntryChangeChannel::Extension, EntryChangeChannel::Api], [EntryChangeChannel::fromClientType(ClientType::Desktop), EntryChangeChannel::fromClientType(ClientType::Extension), EntryChangeChannel::fromClientType(ClientType::Web)]);

        $voided = TimeEntryRecord::fromEntry($entry);
        $entry->void(new DateTimeImmutable(), '7', null);
        self::assertNotSame($voided->version(), TimeEntryRecord::fromEntry($entry)->version(), 'a void changes the version');
        self::assertTrue(TimeEntryRecord::fromEntry($entry)->isVoided());
    }

    public function testTheCorrectionCarriesWhoHowAndWhy(): void
    {
        $correction = (new TimeEntryCorrection())->withDescription('Spec')->withNote('n')->by(EntryChangeChannel::Cli, '9', '  batch fix ');
        self::assertSame(['Spec', true, EntryChangeChannel::Cli, '9', 'batch fix'], [$correction->description, $correction->changesDescription, $correction->channel, $correction->actorId, $correction->cleanReason()]);
        self::assertNull((new TimeEntryCorrection())->cleanReason());
        $this->expectException(InvalidArgumentException::class);
        new TimeEntryCorrection(reason: str_repeat('r', 256));
    }

    public function testTheHistoryNeedsTheEntryOrItsTimesheet(): void
    {
        $entry    = $this->entry();
        $history  = new TimeEntryHistory($this->entries, $this->revisions(), $this->guard());
        $stranger = new TestUser('8', 'bob@example.com');
        self::assertNull($history->forViewer($stranger, $entry->getId()));
        self::assertNull($history->forViewer($this->owner, 'missing'));
        self::assertSame($entry, $history->forViewer($this->owner, $entry->getId())['entry'] ?? null);

        $unscoped = new TimeEntry($this->owner, 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, TimeEntrySource::Web);
        $this->entries->save($unscoped);
        self::assertNull($history->forViewer($stranger, $unscoped->getId()), 'an entry without a scope has no timesheet to read it through');
        self::assertSame('7', TimeTrackUserRef::ofId(TestUser::class, '7')->id);
    }

    private function entry(): TimeEntry
    {
        $start = new DateTimeImmutable('2026-11-10 09:00:00Z');
        $entry = (new TimeEntry($this->owner, 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Desktop))->assignScopeKey('org-a');
        $this->entries->save($entry);

        return $entry;
    }

    private function timers(): InMemoryActiveTimerRepository
    {
        return $this->timers ??= new InMemoryActiveTimerRepository();
    }

    private function revisions(): TimeEntryRevisionRepositoryInterface
    {
        $test = $this;

        return new class($test) implements TimeEntryRevisionRepositoryInterface {
            public function __construct(private readonly TimeEntryVoidServiceTest $test)
            {
            }

            public function append(TimeEntryRevision $revision): void
            {
                $this->test->record($revision);
            }

            public function lastSeq(string $entryId): int
            {
                return $this->test->revisionCount();
            }

            public function forEntry(string $entryId): array
            {
                return [];
            }
        };
    }

    /** @internal for the in-memory revision store */
    public function record(TimeEntryRevision $revision): void
    {
        $this->revisionRows[] = $revision;
    }

    /** @internal for the in-memory revision store */
    public function revisionCount(): int
    {
        return count($this->revisionRows);
    }

    /**
     * Since 2.6.0: the host path asks the `edit` check with the change it guards (both events).
     */
    public function testTheEditCheckSaysVoidOrUnvoid(): void
    {
        $kinds = [];
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event) use (&$kinds): void {
            $kinds[] = $event->getChange();
        });
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, static function (TimeEntryIdAccessCheckEvent $event) use (&$kinds): void {
            $kinds[] = $event->getChange();
        });
        $entry = $this->entry();

        $this->service()->void($this->owner, $entry);
        $this->service()->unvoid($this->owner, $entry);

        self::assertSame([TimeEntryChangeKind::Void, TimeEntryChangeKind::Void, TimeEntryChangeKind::Unvoid, TimeEntryChangeKind::Unvoid], $kinds);
    }

    private function guard(): TeamAccessGuard
    {
        return new TeamAccessGuard(new StubTeamContextProvider([], false), $this->dispatcher, ['ROLE_ADMIN'], true, false);
    }

    private function service(?CorrelationIdProviderInterface $correlation = null, bool $serviceAccount = false): TimeEntryVoidService
    {
        $policy = new class($serviceAccount) implements ServiceAccountPolicyInterface {
            public function __construct(private readonly bool $answer)
            {
            }

            public function isServiceAccount(TimeTrackUserRef $user): bool
            {
                return $this->answer;
            }
        };

        return new TimeEntryVoidService($this->entries, $this->timers(), $this->revisions(), $this->guard(), null, $this->dispatcher, $correlation, $policy, new MockClock('2026-11-12 10:00:00'), $this->logger);
    }

    private function expectRefusal(string $code, callable $operation): void
    {
        try {
            $operation();
            self::fail('expected ' . $code);
        } catch (TimeEntryVoidRefusedException $exception) {
            self::assertSame($code, $exception->errorCode);
        }
    }
}
