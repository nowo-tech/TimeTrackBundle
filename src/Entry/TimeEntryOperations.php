<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Entry;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\TimeTrackBundle\Access\ExactTimeEntryLookup;
use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\EntryRevisionKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\WriteKind;
use Nowo\TimeTrackBundle\Event\TimeEntryCorrectedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\ManualEntryException;
use Nowo\TimeTrackBundle\Exception\TimeAllocationException;
use Nowo\TimeTrackBundle\Exception\TimeEntryCorrectionException;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Port\Internal\UserReferenceResolverInterface;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Repository\ActiveTimerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingFindableTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserSerialisedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Nowo\TimeTrackBundle\Service\ManualEntryService;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Subject\TimeAllocationPatch;
use Nowo\TimeTrackBundle\Subject\TimeSubjectRef;
use Nowo\TimeTrackBundle\Support\EntryOverlap;
use Nowo\TimeTrackBundle\Support\NoteSanitizer;
use Nowo\TimeTrackBundle\Support\StorageTime;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\UserRef\Entity\HostUser;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function hash_equals;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;

use const PHP_INT_MAX;

/**
 * Since 1.40.0: the bundle's {@see TimeEntryOperationsInterface} (public service, service id = the interface), on the
 * bundle's stores and entity manager (private or `database.entity_manager`). Stateless: every call reads the entry,
 * the owner and the host ports again (FrankenPHP worker mode, kernel reset false).
 */
final readonly class TimeEntryOperations implements TimeEntryOperationsInterface
{
    /** Integer identifier types of a `user_class` (an id that is not a positive integer in range names no user). */
    private const INTEGER_ID_TYPES = ['smallint' => 32_767, 'integer' => 2_147_483_647, 'bigint' => PHP_INT_MAX];

    /** UUID identifier types (an id that is not a canonical UUID names no user). */
    private const UUID_ID_TYPES = ['guid', 'uuid'];

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * @param EntityManagerInterface $entityManager The bundle's entity manager (private or `database.entity_manager`): owners by id
     * @param string $userClass `user_class`
     * @param UserReferenceResolverInterface|null $userReferences Creates the host-user row of a new owner (`user_mapping: id`)
     * @param int $maxAgeDays Since 1.40.1: `manual_entries.max_age_days`, the default oldest new start of a correction
     */
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private ActiveTimerRepositoryInterface $timers,
        private ManualEntryService $manualEntries,
        private EntityManagerInterface $entityManager,
        private string $userClass,
        private ?UserReferenceResolverInterface $userReferences = null,
        private ?PeriodLockGuard $periodLockGuard = null,
        private ?ServiceAccountPolicyInterface $serviceAccounts = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        private int $maxAgeDays = 31,
        // Since 2.5.0: the revision row of every correction, and the correlation id it carries (null = none).
        private ?TimeEntryRevisionRepositoryInterface $revisions = null,
        private ?CorrelationIdProviderInterface $correlation = null,
    ) {
        $this->clock  = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * {@inheritDoc}
     */
    public function correct(TimeTrackUserRef|string|int $owner, string $entryId, string $expectedVersion, TimeEntryCorrection $correction): TimeEntryCorrectionResult
    {
        $ownerId = $this->ownerId($owner);
        $entry   = $ownerId === null ? null : ExactTimeEntryLookup::find($this->entries, $entryId);
        $user    = $entry?->getUser();
        if (!$entry instanceof TimeEntry || $ownerId === null || $entry->getUserId() !== $ownerId || $entry->isAnonymised() || !$user instanceof UserInterface) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::NOT_FOUND);
        }
        // Since 2.1.0 (§7.1): a subject or activity type the correction sets is checked before the owner's lock, for the
        // owner, in the entry's scope; an unchanged subject is not asked again (Q-TS-8).
        $patch = $correction->allocation ?? TimeAllocationPatch::keep();
        $guard = $this->manualEntries->allocationGuard();
        if ($patch->changesSubjectOf($entry->subject()) && $patch->subject instanceof TimeSubjectRef) {
            $guard->assertSubject($user, $entry->getScopeKey(), $patch->subject, $entry->hasTask());
        }
        if ($patch->changesActivityTypeOf($entry->getActivityTypeKey()) && $patch->activityTypeKey !== null) {
            $guard->activityType($entry->getScopeKey(), $patch->activityTypeKey, null, $user);
        }

        try {
            // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
            $result = $this->entries instanceof UserSerialisedTimeEntryRepositoryInterface
                ? $this->entries->inUserTransaction($user, fn (): TimeEntryCorrectionResult => $this->correctLocked($user, $ownerId, $entryId, $expectedVersion, $correction))
                : $this->correctLocked($user, $ownerId, $entryId, $expectedVersion, $correction);
        } catch (UniqueConstraintViolationException $race) {
            // Since 2.5.0 (audit ZEL-TT-I2): two writers took the same revision `seq`: nothing written, retry.
            throw TransientStorageFailure::fromPrevious($race, 1);
        }
        if (!$result->changed) {
            return $result;
        }

        try {
            $this->eventDispatcher?->dispatch(
                new TimeEntryCorrectedEvent($entryId, $ownerId, $result->before, $result->after, $result->changedFields, StorageTime::normalize($this->clock->now()), EntryChangeSet::between($result->before, $result->after), $correction->actorId ?? $ownerId, $correction->channel->value, $correction->cleanReason(), $result->correlationId),
                TimeTrackEvents::TIME_ENTRY_CORRECTED,
            );
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack entry-corrected listener failed.', ['bundle' => 'time_track', 'action' => 'entry_correct', 'exception' => $exception::class]);
        }
        $this->logger->info('TimeTrack entry corrected.', ['bundle' => 'time_track', 'action' => 'entry_correct', 'fields' => $result->changedFields]);

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function createManual(TimeTrackUserRef|string|int $owner, ManualTimeEntryDraft $draft): TimeEntryRecord
    {
        $user  = $this->ownerUser($owner) ?? throw new ManualEntryException(ManualEntryException::UNKNOWN_USER);
        $entry = $this->manualEntries->create(
            $user,
            $draft->allocation(),
            $draft->startedAt,
            $draft->endedAt,
            TimeEntrySource::Manual,
            $draft->note,
            $draft->metadata,
            $draft->maxAgeDays,
            billable: $draft->billable,
            channel: $draft->channel,
            description: $draft->description,
            scopeKey: $draft->scopeKey,
        );

        return TimeEntryRecord::fromEntry($entry);
    }

    /**
     * The correction itself, inside the owner's unit: the entry read again (row lock with a locking store), every check
     * repeated on it, then the write.
     */
    private function correctLocked(UserInterface $user, string $ownerId, string $entryId, string $expectedVersion, TimeEntryCorrection $correction): TimeEntryCorrectionResult
    {
        $current = $this->entries instanceof LockingFindableTimeEntryRepositoryInterface ? $this->entries->findForUpdate($entryId) : ExactTimeEntryLookup::find($this->entries, $entryId);
        if (!$current instanceof TimeEntry || $current->getId() !== $entryId || $current->getUserId() !== $ownerId || $current->isAnonymised()) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::NOT_FOUND);
        }
        if ($current->isReadOnly()) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::READ_ONLY);
        }
        // Since 2.5.0: a voided entry is unvoided first, then corrected.
        if ($current->isVoided()) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::VOIDED);
        }
        $before = TimeEntryRecord::fromEntry($current);
        if (!hash_equals($before->version(), $expectedVersion)) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::CONFLICT);
        }

        $oldStart     = $current->getStartedAt();
        $start        = $correction->startedAt instanceof DateTimeImmutable ? StorageTime::normalize($correction->startedAt) : $oldStart;
        $end          = $correction->endedAt instanceof DateTimeImmutable ? StorageTime::normalize($correction->endedAt) : $current->getEndedAt();
        $startChanged = $start->getTimestamp() !== $oldStart->getTimestamp();
        $timesChanged = $startChanged || $end->getTimestamp() !== $current->getEndedAt()->getTimestamp();
        $span         = $end->getTimestamp() - $start->getTimestamp();
        $this->assertTimes($end, $span, $timesChanged);
        // Audit ZAN-2: a new start no older than the allowed age (the correction's, else `manual_entries.max_age_days`).
        $oldest = $this->clock->now()->getTimestamp() - ($correction->maxAgeDays ?? $this->maxAgeDays) * 86_400;
        if ($startChanged && $start->getTimestamp() < $oldest) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::TOO_OLD);
        }
        $duration = $correction->durationSeconds ?? ($timesChanged ? $span : $current->getDurationSeconds());
        if ($duration > $span) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::INVALID_DURATION);
        }
        $oldMetadata = $current->getMetadata() ?? [];
        $metadata    = $this->patched($oldMetadata, $correction->metadata);
        if (EntryMetadataRules::grewBeyondLimits($oldMetadata, $metadata)) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::METADATA_TOO_LARGE);
        }

        // Since 2.1.0: the allocation as the patch leaves it, on the entry as read under the lock.
        $patch           = $correction->allocation ?? TimeAllocationPatch::keep();
        $subjectChanged  = $patch->changesSubjectOf($current->subject());
        $activityChanged = $patch->changesActivityTypeOf($current->getActivityTypeKey());
        $subject         = $patch->subjectAfter($current->subject());
        // Since 2.6.0 (audit ZER-TT-L1; 2.5.0–2.5.1 checked only a new start): an entry older than the allowed age keeps
        // its times, duration and allocation; only its texts (note, description, other metadata) may still be fixed.
        if (($timesChanged || $duration !== $current->getDurationSeconds() || $subjectChanged || $activityChanged) && $oldStart->getTimestamp() < $oldest) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::TOO_OLD);
        }
        // Audit ZBQ-I5: with an effective `require_activity_type` a correction never clears the activity type.
        if ($activityChanged && $patch->activityTypeAfter($current->getActivityTypeKey()) === null && $this->manualEntries->allocationGuard()->requiresActivityType()) {
            throw new TimeAllocationException(TimeAllocationException::ACTIVITY_TYPE_REQUIRED);
        }
        if ($subjectChanged) {
            $guard = $this->manualEntries->allocationGuard();
            $guard->assertAllowsTask($subject, $current->hasTask());
            $guard->assertMayClearSubject($current->hasTask(), $current->subject(), $subject);
        }
        // Since 2.5.0: the description (cleaned and cut like a note; blank = none).
        $description        = $correction->changesDescription && $correction->description !== null ? TimerService::cleanDescription($correction->description) : null;
        $descriptionChanged = $correction->changesDescription && $description !== $current->getDescription();
        $fields             = [];
        foreach (['started_at' => $startChanged, 'ended_at' => $end->getTimestamp() !== $current->getEndedAt()->getTimestamp(), 'duration_seconds' => $duration !== $current->getDurationSeconds(), 'metadata' => $metadata !== $oldMetadata, 'subject' => $subjectChanged, 'activity_type_key' => $activityChanged, 'description' => $descriptionChanged] as $field => $changed) {
            if ($changed) {
                $fields[] = $field;
            }
        }
        if ($fields === []) {
            return new TimeEntryCorrectionResult($before, $before, []);
        }

        // The period of the old start and of the new one: a locked, approved or submitted period never changes. Read under
        // a shared lock (audit ZAN-1), like the overlap check below.
        $this->periodLockGuard?->assertWritable($user, $current->getScopeKey(), $oldStart, WriteKind::Edit, true);
        if ($startChanged) {
            $this->periodLockGuard?->assertWritable($user, $current->getScopeKey(), $start, WriteKind::Edit, true);
        }
        // Asked per call, never memoised: a service account's entries may overlap (as for manual entries).
        if ($timesChanged && !($this->serviceAccounts?->isServiceAccount(TimeTrackUserRefs::fromUser($user)) ?? false) && EntryOverlap::exists($this->entries, $this->timers, $ownerId, $start, $end, $entryId)) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::OVERLAP);
        }
        $current->applyCorrection($start, $end, $duration, $metadata === [] ? null : $metadata);
        if ($subjectChanged || $activityChanged) {
            $current->allocate($subject, $patch->activityTypeAfter($current->getActivityTypeKey()));
        }
        if ($descriptionChanged) {
            $current->describe($description);
        }
        // Since 2.5.0: marked as corrected, with an immutable revision row in the same unit.
        $now           = StorageTime::normalize($this->clock->now());
        $actor         = $correction->actorId ?? $ownerId;
        $correlationId = $this->correlation?->current()?->value;
        $after         = TimeEntryRecord::fromEntry($current);
        $current->markCorrected($now, $actor);
        if ($this->revisions instanceof TimeEntryRevisionRepositoryInterface) {
            // @igor-ignore - I/O delegate (a row persisted in the store, flushed by this unit); no worker state.
            $this->revisions->append(new TimeEntryRevision($current, $this->revisions->lastSeq($entryId) + 1, EntryRevisionKind::Corrected, EntryChangeSet::between($before, $after), $actor, $correction->channel, $now, $correction->cleanReason(), $correlationId));
        }
        $this->entries->save($current);

        return new TimeEntryCorrectionResult($before, $after, $fields, $correlationId);
    }

    /**
     * @throws TimeEntryCorrectionException
     */
    private function assertTimes(DateTimeImmutable $end, int $span, bool $timesChanged): void
    {
        if ($span <= 0) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::INVALID_RANGE);
        }
        // Audit ZAN-I3: only a change is checked against the 24 h cap, so a forgotten timer's long entry can still get a
        // note or duration fix.
        if ($timesChanged && $span > ManualEntryService::MAX_SECONDS) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::TOO_LONG);
        }
        // Only a change is checked against the clock: an entry stored within the accepted skew keeps its end.
        if ($timesChanged && $end->getTimestamp() > $this->clock->now()->getTimestamp() + ManualEntryService::CLOCK_SKEW_SECONDS) {
            throw new TimeEntryCorrectionException(TimeEntryCorrectionException::IN_FUTURE);
        }
    }

    /**
     * The stored metadata with the patch applied (a null value removes the key; the note is cleaned and cut, and an empty
     * note removes it).
     *
     * @param array<string, mixed> $metadata
     * @param array<string, scalar|null> $patch
     *
     * @return array<string, mixed>
     */
    private function patched(array $metadata, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($key === 'note' && is_string($value)) {
                $value = NoteSanitizer::cleanAndCut($value);
            }
            if ($value === null) {
                unset($metadata[$key]);
            } else {
                $metadata[$key] = $value;
            }
        }

        return $metadata;
    }

    /**
     * The owner's id: a usable id compared byte for byte, or null (empty, padded, invisible characters, longer than 128,
     * or a reference whose user object has another id).
     */
    private function ownerId(TimeTrackUserRef|string|int $owner): ?string
    {
        if ($owner instanceof TimeTrackUserRef) {
            $object = $owner->user();
            $id     = $object !== null && UserIdResolver::idOf($object) !== $owner->id ? null : $owner->id;
        } else {
            $id = is_int($owner) ? (string) $owner : $owner;
        }

        return $id !== null && $id !== '' && DoctrineUserReferenceResolver::isExactId($id) ? $id : null;
    }

    /**
     * The owner as the bundle stores it: the security user a reference carries, else the `user_class` row with exactly
     * this id (relation mapping) or the bundle's host-user row, created when needed (id mapping). Null for an unknown id.
     */
    private function ownerUser(TimeTrackUserRef|string|int $owner): ?UserInterface
    {
        $id = $this->ownerId($owner);
        if ($id === null) {
            return null;
        }
        $object = $owner instanceof TimeTrackUserRef ? $owner->user() : null;
        if ($object instanceof UserInterface) {
            return $object;
        }
        $class = $this->entityManager->getClassMetadata(TimeEntry::class)->getAssociationTargetClass('user');
        if (!$this->isIdOfType($class, $id)) {
            return null;
        }
        $found = $this->entityManager->find($class, $id);
        if ($found === null && $class === HostUser::class) {
            $found = $this->userReferences?->reference(new HostUser($id, $this->userClass));
        }

        return $found instanceof UserInterface && UserIdResolver::idOf($found) === $id ? $found : null;
    }

    /**
     * Whether the id can name a row of the class (an integer or UUID identifier column refuses other values in SQL, and
     * PostgreSQL would fail the whole transaction on them).
     *
     * @param class-string $class
     */
    private function isIdOfType(string $class, string $id): bool
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $type     = $metadata->getTypeOfField($metadata->getSingleIdentifierFieldName());
        if (is_string($type) && isset(self::INTEGER_ID_TYPES[$type])) {
            return preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1 && (string) (int) $id === $id && (int) $id <= self::INTEGER_ID_TYPES[$type];
        }

        return !in_array($type, self::UUID_ID_TYPES, true) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1;
    }
}
