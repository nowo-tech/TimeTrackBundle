<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Entity;

use App\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use LogicException;
use Nowo\TimeTrackBundle\Doctrine\FormerPersonSnapshotListener;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryPerson;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Service\TimeEntryBillableService;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Subject\TimeSubjectRef;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timer\HostTimerApi;
use Nowo\TimeTrackBundle\Timer\TimerChannel;
use Nowo\TimeTrackBundle\Timesheet\ScopeKeys;
use Nowo\TimeTrackBundle\ValueObject\Uuid;

use function hash;
use function str_starts_with;
use function strlen;
use function substr;

use const DATE_ATOM;

/**
 * Closed time entry: task snapshot, start, end, duration and source. Since 1.11 an entry may also be imported from
 * another tool ({@see TimeEntrySource::Import}): it then carries an external identity (unique pair), and is read-only.
 *
 * Since 1.15 an entry may have no user (owner rule 2026-11-06: tracked time is not lost, including when a user is
 * deleted): the imported hours of a former person who never had an account, or an entry whose user was deleted
 * (`user_id` is `ON DELETE SET NULL`). It then shows under `person_name_snapshot`; `person_ref` is the opaque identity
 * erasure and export look it up by; {@see self::isAnonymised()} entries keep their time and nothing else about the person.
 *
 * Since 1.36.0 (Beacon spec 250, `entries.allow_without_task`) a live entry may have no task: `task_id` is NULL (so no
 * query by task or board ever reaches it), the title snapshot is empty and the user's free text is the `description`.
 * {@see self::getTaskId()} keeps its string type and returns ''; {@see self::hasTask()} and {@see self::taskIdOrNull()}
 * tell the case apart.
 *
 * Since 2.1.0 (Beacon spec 256) an entry may carry a subject (`subject_type` + `subject_id`, both or neither: a task and a
 * subject only for a subject type that allows tasks) and an activity type (`activity_type_key`). Erasure keeps them: they
 * describe the work, not the person.
 */
#[ORM\Entity]
#[ORM\Table(name: 'time_track_entries')]
#[ORM\Index(name: 'time_track_entries_user_idx', columns: ['user_id'])]
#[ORM\Index(name: 'time_track_entries_task_idx', columns: ['task_id'])]
#[ORM\Index(name: 'time_track_entries_started_idx', columns: ['started_at'])]
// Since 1.11: keyset purges and reports by end time (same name and columns as Beacon's own migration, so adopting it is a no-op).
#[ORM\Index(name: 'time_track_entries_ended_idx', columns: ['ended_at', 'id'])]
#[ORM\Index(name: 'idx_time_track_entries_source', columns: ['source'])]
#[ORM\UniqueConstraint(name: 'uniq_time_track_entries_external', columns: ['external_source', 'external_id'])]
// Since 1.13: period queries and lock checks per tenant scope.
#[ORM\Index(name: 'idx_time_track_entries_user_scope_started', columns: ['user_id', 'scope_key', 'started_at'])]
// Since 1.15: erasure and export of a former person.
#[ORM\Index(name: 'idx_time_track_entries_person_ref', columns: ['person_ref'])]
// Since 1.25.0: agent time vs people's time over a range (service accounts, channel).
#[ORM\Index(name: 'idx_time_track_entries_origin', columns: ['service_account', 'channel', 'started_at'])]
// Since 2.1.0 (Beacon spec 256): subject and activity type totals per tenant.
#[ORM\Index(name: 'idx_time_track_entries_scope_subject', columns: ['scope_key', 'subject_type', 'subject_id', 'started_at'])]
#[ORM\Index(name: 'idx_time_track_entries_scope_activity', columns: ['scope_key', 'activity_type_key', 'started_at'])]
class TimeEntry
{
    /**
     * Title shown instead of the snapshot of an imported entry whose task the owner cannot see, when no translator is
     * available (the client API translates `reports.task_not_visible` when it has one).
     */
    public const HIDDEN_TASK_TITLE = 'Task not visible';

    /** Since 1.15: prefix of the {@see self::$personRef} of an entry that belonged to a user account. */
    public const USER_REF_PREFIX = 'user:';

    /** Since 1.15: `metadata.closed_by` of an entry whose running timer was closed because its user was being deleted. */
    public const CLOSED_BY_USER_DELETION = 'user_deletion';

    /**
     * Since 1.25.0: `metadata.closed_by` of an entry whose running timer was stopped by a new start of the same account
     * ({@see HostTimerApi::start()}). Reserved: a client cannot set it.
     */
    public const CLOSED_BY_REPLACED = 'replaced';

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    /** Since 1.11: the importing system and its scope, e.g. "clickup:<directory id>" (null for live entries). */
    #[ORM\Column(name: 'external_source', type: 'string', length: 64, nullable: true)]
    private ?string $externalSource = null;

    /** Since 1.11: the entry's id in the importing system (unique with the source). */
    #[ORM\Column(name: 'external_id', type: 'string', length: 128, nullable: true)]
    private ?string $externalId = null;

    /** Since 1.11: billable flag when the source tool has one. */
    #[ORM\Column(type: 'boolean', nullable: true)]
    private ?bool $billable = null;

    /** Since 1.11: plain-text description, kept in full (no length cap). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /**
     * Since 1.13: host tenant scope at write time (timesheets); null = unknown (pre-1.13 rows until back-filled, or
     * timesheets off). A null-scope entry belongs to no timesheet.
     */
    #[ORM\Column(name: 'scope_key', type: 'string', length: 64, nullable: true)]
    private ?string $scopeKey = null;

    /** Since 1.15: the person's name when the entry has no user (null = unknown or anonymised). */
    #[ORM\Column(name: 'person_name_snapshot', type: 'string', length: 255, nullable: true)]
    private ?string $personNameSnapshot = null;

    /**
     * Since 1.15: opaque identity of the person, host-given for a former person ({@see ImportedTimeEntryPerson::$ref}),
     * {@see self::USER_REF_PREFIX} + user id once the entry's user is being or was deleted. Null while a user owns the
     * entry, after a delete the bundle did not see and after anonymising.
     */
    #[ORM\Column(name: 'person_ref', type: 'string', length: 69, nullable: true)]
    private ?string $personRef = null;

    /** Since 1.15: when the person was anonymised; an anonymised entry is never written again. */
    #[ORM\Column(name: 'anonymised_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $anonymisedAt = null;

    /**
     * Since 1.25.0: the channel the entry was written through (`api`, `mcp`, … from {@see HostTimerApi} or a host's
     * manual entry; null for the client API, the web UI and imports). Validated by {@see TimerChannel}.
     */
    #[ORM\Column(name: 'channel', type: 'string', length: 16, nullable: true)]
    private ?string $channel = null;

    /** Since 1.25.0: the entry belongs to a service account (agent), per {@see ServiceAccountPolicyInterface}. */
    #[ORM\Column(name: 'service_account', type: 'boolean', options: ['default' => false])]
    private bool $serviceAccount = false;

    /** Since 2.1.0: the type of the subject the time is logged on (null = none; set together with the id). */
    #[ORM\Column(name: 'subject_type', type: 'string', length: 32, nullable: true)]
    private ?string $subjectType = null;

    /** Since 2.1.0: the host's id of the subject (null = none; set together with the type). */
    #[ORM\Column(name: 'subject_id', type: 'string', length: 64, nullable: true)]
    private ?string $subjectId = null;

    /** Since 2.1.0: the activity type key (null = none). */
    #[ORM\Column(name: 'activity_type_key', type: 'string', length: 64, nullable: true)]
    private ?string $activityTypeKey = null;

    /** Since 2.5.0: when the entry was voided (null = counts). A voided entry is kept and listed but excluded from every total. */
    #[ORM\Column(name: 'voided_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $voidedAt = null;

    /** Since 2.5.0: the id of the user who voided it (compared in PHP only, never in SQL). */
    #[ORM\Column(name: 'voided_by', type: 'string', length: 191, nullable: true)]
    private ?string $voidedBy = null;

    /** Since 2.5.0: the reason given when it was voided (plain text, at most 255 characters). */
    #[ORM\Column(name: 'void_reason', type: 'string', length: 255, nullable: true)]
    private ?string $voidReason = null;

    /** Since 2.5.0: when the entry was last corrected (null = never). */
    #[ORM\Column(name: 'corrected_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $correctedAt = null;

    /** Since 2.5.0: the id of the user who last corrected it (compared in PHP only, never in SQL). */
    #[ORM\Column(name: 'corrected_by', type: 'string', length: 191, nullable: true)]
    private ?string $correctedBy = null;

    /** Since 2.5.0: how many corrections the entry had (0 = never corrected). */
    #[ORM\Column(name: 'correction_count', type: 'integer', options: ['default' => 0])]
    private int $correctionCount = 0;

    /**
     * Creates a time entry.
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
        private ?object $user,
        // Since 1.36.0 nullable: null = an entry without a task.
        #[ORM\Column(name: 'task_id', type: 'string', length: 36, nullable: true)]
        private ?string $taskId,
        #[ORM\Column(name: 'task_title_snapshot', type: 'string', length: 255)]
        private string $taskTitleSnapshot,
        #[ORM\Column(name: 'board_id_snapshot', type: 'string', length: 36, nullable: true)]
        private ?string $boardIdSnapshot,
        #[ORM\Column(name: 'started_at', type: 'datetime_immutable')]
        private DateTimeImmutable $startedAt,
        #[ORM\Column(name: 'ended_at', type: 'datetime_immutable')]
        private DateTimeImmutable $endedAt,
        #[ORM\Column(name: 'duration_seconds', type: 'integer')]
        private int $durationSeconds,
        #[ORM\Column(type: 'string', length: 16, enumType: TimeEntrySource::class)]
        private TimeEntrySource $source,
        /** @var array<string, mixed> */
        #[ORM\Column(type: 'json', nullable: true)]
        private ?array $metadata = null,
        ?DateTimeImmutable $createdAt = null,
    ) {
        $this->id        = Uuid::generate()->toString();
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    /**
     * Since 1.11: a new imported entry ({@see TimeEntrySource::Import}) from validated data; use
     * {@see ImportedTimeEntryWriter}, which validates and deduplicates.
     *
     * @internal
     */
    public static function imported(?object $user, ImportedTimeEntryData $data): self
    {
        $entry = new self($user, $data->taskId, $data->taskTitle, $data->boardId, $data->startedAt, $data->endedAt, $data->durationSeconds, TimeEntrySource::Import);
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->externalSource = $data->externalSource;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->externalId = $data->externalId;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->billable = $data->billable;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->description = $data->description;

        return $entry;
    }

    /**
     * Since 1.15: a new imported entry of a person with no user account; use {@see ImportedTimeEntryWriter}.
     *
     * @internal
     */
    public static function importedForPerson(ImportedTimeEntryPerson $person, ImportedTimeEntryData $data): self
    {
        $entry = self::imported(null, $data);
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->personRef = $person->ref;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->personNameSnapshot = $person->name;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $entry->scopeKey = $person->scopeKey === null ? null : ScopeKeys::assertUsable($person->scopeKey);

        return $entry;
    }

    /**
     * Since 1.15: the person of this ownerless imported entry changed their name.
     *
     * @internal used by the imported-entry writer only
     */
    public function applyPersonName(?string $name): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personNameSnapshot = $name;
    }

    /**
     * Since 1.15: this loaded entry's user is being deleted in the current flush: the same result the foreign key and the
     * bulk snapshot give the rows, so the entity holds no reference to a removed user.
     *
     * @internal used by {@see FormerPersonSnapshotListener} only
     */
    public function detachDeletedUser(string $personRef, ?string $name): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->user = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personRef = $personRef;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personNameSnapshot = $name;
    }

    /**
     * Since 1.15: what anonymising does to this entity, for one loaded in the current flush (the store does the same in bulk).
     *
     * @internal used by {@see FormerPersonSnapshotListener} only
     */
    public function anonymiseInPlace(DateTimeImmutable $at): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->user = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personRef = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personNameSnapshot = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->description = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->taskTitleSnapshot = '';
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->metadata = self::anonymisedMetadata($this->metadata);
        if ($this->externalSource !== null && $this->externalId !== null) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->externalId = self::anonymisedExternalId($this->externalSource, $this->externalId);
        }
        // Since 2.5.0 (audit ZEL-TT-M2): the void reason is free text too.
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidReason = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->anonymisedAt = $at;
    }

    /**
     * Since 1.15: the metadata an anonymised entry keeps: only the {@see self::CLOSED_BY_USER_DELETION} mark, which is not
     * personal data and explains the end time.
     *
     * @param array<string, mixed>|null $metadata
     *
     * @return array<string, mixed>|null
     */
    public static function anonymisedMetadata(?array $metadata): ?array
    {
        return (($metadata ?? [])['closed_by'] ?? null) === self::CLOSED_BY_USER_DELETION ? ['closed_by' => self::CLOSED_BY_USER_DELETION] : null;
    }

    /**
     * Since 1.15: the external id an anonymised entry keeps: a hash, so a re-sync still finds it and writes nothing, and the
     * remote entry is not named. A pseudonym: whoever holds the remote id can recompute it, and a small id space can be enumerated.
     */
    public static function anonymisedExternalId(string $externalSource, string $externalId): string
    {
        return 'anon:' . hash('sha256', $externalSource . "\0" . $externalId);
    }

    /**
     * Since 1.15: a host user now stands for the former person of this ownerless entry; the snapshot goes.
     *
     * @internal used by the imported-entry writer only
     */
    public function claimFor(object $user): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->user = $user;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personRef = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->personNameSnapshot = null;
    }

    /**
     * Since 1.11: applies newer imported data (same external identity); true when a field changed.
     *
     * @internal used by the imported-entry writer only
     */
    public function applyImport(ImportedTimeEntryData $data): bool
    {
        if (!$this->differsFromImport($data)) {
            return false;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->taskId = $data->taskId;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->taskTitleSnapshot = $data->taskTitle;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->boardIdSnapshot = $data->boardId;
        if ($this->startedAt->getTimestamp() !== $data->startedAt->getTimestamp()) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->startedAt = $data->startedAt;
        }
        if ($this->endedAt->getTimestamp() !== $data->endedAt->getTimestamp()) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->endedAt = $data->endedAt;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->durationSeconds = $data->durationSeconds;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->billable = $data->billable;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->description = $data->description;

        return true;
    }

    /**
     * Since 1.13: whether {@see self::applyImport()} would change a field (checked before the period lock).
     *
     * @internal used by the imported-entry writer only
     */
    public function differsFromImport(ImportedTimeEntryData $data): bool
    {
        $before = [$this->taskId, $this->taskTitleSnapshot, $this->boardIdSnapshot, $this->startedAt->getTimestamp(), $this->endedAt->getTimestamp(), $this->durationSeconds, $this->billable, $this->description];
        $after  = [$data->taskId, $data->taskTitle, $data->boardId, $data->startedAt->getTimestamp(), $data->endedAt->getTimestamp(), $data->durationSeconds, $data->billable, $data->description];

        return $before !== $after;
    }

    /**
     * Entry id (UUID).
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Entry owner. Since 1.15 null when the entry has no user: a former person's imported hours, or the user was deleted.
     */
    public function getUser(): ?object
    {
        return $this->user;
    }

    /**
     * Since 1.18: id of the entry owner as a string (null for an ownerless entry), without loading the user.
     */
    public function getUserId(): ?string
    {
        return UserIdResolver::idOf($this->user);
    }

    /**
     * Since 1.15: whether the entry has no user. It shows under {@see self::getPersonName()}.
     */
    public function isOwnerless(): bool
    {
        return $this->user === null;
    }

    /**
     * Since 1.15: the name of the person of an ownerless entry (null = show a generic "former person").
     */
    public function getPersonName(): ?string
    {
        return $this->user === null ? $this->personNameSnapshot : null;
    }

    /**
     * Since 1.15: opaque identity of the person for erasure and export; hosts never show it.
     */
    public function getPersonRef(): ?string
    {
        return $this->personRef;
    }

    /**
     * Since 1.15: id of the deleted user this ownerless entry belonged to, while it is known (null otherwise): timesheets
     * keep the same id as `owner_ref`, so the period lock still holds for the entry.
     */
    public function getFormerUserId(): ?string
    {
        return $this->user === null ? self::formerUserIdOf($this->personRef) : null;
    }

    /**
     * Since 1.15: the user id inside a {@see self::getPersonRef()} value (null for a host-given person reference).
     */
    public static function formerUserIdOf(?string $personRef): ?string
    {
        return $personRef !== null && str_starts_with($personRef, self::USER_REF_PREFIX) ? substr($personRef, strlen(self::USER_REF_PREFIX)) : null;
    }

    /**
     * Since 1.15: whether the entry comes from a timer that was still running when its user was deleted, so its end is the
     * deletion time and not a stop by the person. Anonymising keeps this mark.
     */
    public function isClosedByUserDeletion(): bool
    {
        return (($this->metadata ?? [])['closed_by'] ?? null) === self::CLOSED_BY_USER_DELETION;
    }

    /**
     * Since 1.25.0: why the bundle closed the entry's timer: {@see self::CLOSED_BY_REPLACED} (a new start of the same
     * account), {@see self::CLOSED_BY_USER_DELETION}, or null (a stop by the person or the client, or not a timer).
     */
    public function closedBy(): ?string
    {
        $closedBy = ($this->metadata ?? [])['closed_by'] ?? null;

        return $closedBy === self::CLOSED_BY_REPLACED || $closedBy === self::CLOSED_BY_USER_DELETION ? $closedBy : null;
    }

    /**
     * Since 1.15: whether the person was anonymised (no name, reference, free text or task title; the external id is
     * hashed; the time stays). Pseudonymised rather than anonymous in the GDPR sense unless the host has assessed it: task
     * id, board, tenant and exact times stay, and in a small team they can single someone out.
     */
    public function isAnonymised(): bool
    {
        return $this->anonymisedAt instanceof DateTimeImmutable;
    }

    /**
     * Since 1.15: when the person was anonymised.
     */
    public function getAnonymisedAt(): ?DateTimeImmutable
    {
        return $this->anonymisedAt;
    }

    /**
     * Tracked task id; since 1.36.0 '' for an entry without a task ({@see self::hasTask()}, {@see self::taskIdOrNull()}).
     */
    public function getTaskId(): string
    {
        return $this->taskId ?? '';
    }

    /**
     * Since 1.36.0: whether the entry is on a task (false = an entry without a task).
     */
    public function hasTask(): bool
    {
        return $this->taskId !== null;
    }

    /**
     * Since 1.36.0: the task id, null for an entry without a task.
     */
    public function taskIdOrNull(): ?string
    {
        return $this->taskId;
    }

    /**
     * Task title when the timer started.
     */
    public function getTaskTitleSnapshot(): string
    {
        return $this->taskTitleSnapshot;
    }

    /**
     * Board id when the timer started.
     */
    public function getBoardIdSnapshot(): ?string
    {
        return $this->boardIdSnapshot;
    }

    /**
     * Start time.
     */
    public function getStartedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    /**
     * End time.
     */
    public function getEndedAt(): DateTimeImmutable
    {
        return $this->endedAt;
    }

    /**
     * Duration in seconds.
     */
    public function getDurationSeconds(): int
    {
        return $this->durationSeconds;
    }

    /**
     * Client that recorded the entry.
     */
    public function getSource(): TimeEntrySource
    {
        return $this->source;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    /**
     * Since 1.11: the importing system and scope (null for live entries).
     */
    public function getExternalSource(): ?string
    {
        return $this->externalSource;
    }

    /**
     * Since 1.11: the entry's id in the importing system (null for live entries).
     */
    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    /**
     * Since 1.11: billable flag (null = unknown).
     */
    public function getBillable(): ?bool
    {
        return $this->billable;
    }

    /**
     * Since 1.21: sets the billable flag (null = unknown); true when it changed. No checks here: use
     * {@see TimeEntryBillableService}, which authorises, honours the period lock and audits.
     *
     * @internal used by the bundle's services only (a new entry's default, the billable service)
     */
    public function markBillable(?bool $billable): bool
    {
        if ($this->billable === $billable) {
            return false;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->billable = $billable;

        return true;
    }

    /**
     * Since 1.40.0: corrects the times, the duration and the metadata of a live entry. No checks here: use
     * {@see TimeEntryOperationsInterface::correct()}, which scopes the change to the owner, re-reads the row under the
     * owner's lock, compares the expected version and honours the period lock.
     *
     * @param array<string, mixed>|null $metadata The whole new metadata (null = none)
     *
     * @throws LogicException When the entry is imported (read-only) or anonymised
     *
     * @internal used by the bundle's services only
     */
    public function applyCorrection(DateTimeImmutable $startedAt, DateTimeImmutable $endedAt, int $durationSeconds, ?array $metadata): void
    {
        if ($this->isReadOnly() || $this->isAnonymised()) {
            throw new LogicException('Only a live entry that is not anonymised can be corrected.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->startedAt = $startedAt;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->endedAt = $endedAt;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->durationSeconds = $durationSeconds;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->metadata = $metadata;
    }

    /**
     * Since 2.5.0: marks the entry as corrected (when, by whom, one more correction). The revision row is written by the
     * service in the same unit.
     *
     * @internal used by the bundle's services only
     */
    public function markCorrected(DateTimeImmutable $at, ?string $by): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->correctedAt = $at;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->correctedBy = $by;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        ++$this->correctionCount;
    }

    /**
     * Since 2.5.0: voids the entry (kept, listed and exported, excluded from every total). No checks here: use
     * {@see TimeEntryVoidService}.
     *
     * Since 2.9.0 (TT-VOID-IMPORTED) `$allowImported` (the `imports.voidable` option) lets an imported (read-only) entry be
     * voided too; it stays read-only for every other change (edit, resume, correction).
     *
     * @param bool $allowImported Since 2.9.0: accept an imported entry (false = refused, as up to 2.8)
     *
     * @throws LogicException When the entry is imported (read-only, unless allowed), anonymised or already voided
     *
     * @internal used by the bundle's services only
     */
    public function void(DateTimeImmutable $at, ?string $by, ?string $reason, bool $allowImported = false): void
    {
        if (($this->isReadOnly() && !$allowImported) || $this->isAnonymised() || $this->isVoided()) {
            throw new LogicException('Only a live, counting entry that is not anonymised can be voided.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidedAt = $at;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidedBy = $by;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidReason = $reason;
    }

    /**
     * Since 2.5.0: makes a voided entry count again. Since 2.9.0 also a voided imported entry (only the
     * `imports.voidable` paths of {@see TimeEntryVoidService} can void one).
     *
     * @throws LogicException When the entry is not voided
     *
     * @internal used by the bundle's services only
     */
    public function unvoid(): void
    {
        if (!$this->isVoided()) {
            throw new LogicException('Only a voided entry can be unvoided.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidedAt = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidedBy = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->voidReason = null;
    }

    /** Since 2.5.0: whether the entry is voided (excluded from every total). */
    public function isVoided(): bool
    {
        return $this->voidedAt instanceof DateTimeImmutable;
    }

    /** Since 2.5.0: when it was voided (null = it counts). */
    public function getVoidedAt(): ?DateTimeImmutable
    {
        return $this->voidedAt;
    }

    /** Since 2.5.0: who voided it (user id; null when it counts or the actor was erased). */
    public function getVoidedBy(): ?string
    {
        return $this->voidedBy;
    }

    /** Since 2.5.0: the reason given when it was voided. */
    public function getVoidReason(): ?string
    {
        return $this->voidReason;
    }

    /** Since 2.5.0: whether the entry was ever corrected. */
    public function isCorrected(): bool
    {
        return $this->correctionCount > 0;
    }

    /** Since 2.5.0: when it was last corrected (null = never). */
    public function getCorrectedAt(): ?DateTimeImmutable
    {
        return $this->correctedAt;
    }

    /** Since 2.5.0: who last corrected it (user id; null = never, or the actor was erased). */
    public function getCorrectedBy(): ?string
    {
        return $this->correctedBy;
    }

    /** Since 2.5.0: how many corrections it had. */
    public function getCorrectionCount(): int
    {
        return $this->correctionCount;
    }

    /**
     * Since 2.1.0: the subject the time is logged on, or null (also for a pair a host wrote by hand that breaks the
     * column contract: the `check-allocation` command reports it).
     */
    public function subject(): ?TimeSubjectRef
    {
        return TimeSubjectRef::tryFromColumns($this->subjectType, $this->subjectId);
    }

    /**
     * Since 2.1.0: the activity type key, or null.
     */
    public function getActivityTypeKey(): ?string
    {
        return $this->activityTypeKey;
    }

    /**
     * Since 2.1.0: sets the subject and the activity type of a live entry. No checks here: the write services check
     * `canLog`, the provider's `allowsTask()`, the activity type, the period lock and the version before.
     *
     * @throws LogicException When the entry is imported (read-only) or anonymised
     *
     * @internal used by the bundle's services only
     */
    public function allocate(?TimeSubjectRef $subject, ?string $activityTypeKey): self
    {
        if ($this->isReadOnly() || $this->isAnonymised()) {
            throw new LogicException('Only a live entry that is not anonymised can be allocated.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->subjectType = $subject?->type;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->subjectId = $subject?->id;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->activityTypeKey = $activityTypeKey;

        return $this;
    }

    /**
     * Since 1.11: plain-text description (null = none).
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Since 1.36.0: sets the free text of a new entry without a task (the timer and manual-entry services call it; the
     * caller cleans it). Anonymising clears it like every description.
     *
     * @internal
     */
    public function describe(?string $description): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->description = $description;

        return $this;
    }

    /**
     * Since 1.11: imported entries are read-only (they can only be deleted).
     */
    public function isReadOnly(): bool
    {
        return $this->source->isReadOnly();
    }

    /**
     * Since 1.13: tenant scope of the entry (null = unknown, belongs to no timesheet).
     */
    public function getScopeKey(): ?string
    {
        return $this->scopeKey;
    }

    /**
     * Since 1.13: sets the tenant scope (the timer service and the import writer at write time, the back-fill command
     * afterwards). At most 64 bytes; since 1.24.1 (REQ-SEC-006) a key with a leading or trailing space, another blank, a
     * control, format or invisible character or invalid UTF-8 is refused ({@see ScopeKeys::isUsable()}).
     *
     * @internal
     *
     * @throws InvalidArgumentException When the key is not usable
     */
    public function assignScopeKey(?string $scopeKey): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->scopeKey = $scopeKey === null ? null : ScopeKeys::assertUsable($scopeKey);

        return $this;
    }

    /**
     * Creation time.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Since 1.25.0: the channel the entry was written through (`api`, `mcp`, …), or null (client API, web UI, import).
     */
    public function channel(): ?string
    {
        return $this->channel;
    }

    /**
     * Since 1.25.0: whether the entry belongs to a service account (agent) rather than a person.
     */
    public function isServiceAccount(): bool
    {
        return $this->serviceAccount;
    }

    /**
     * Since 1.25.0: sets the channel and the service-account mark of a new entry (the bundle's writers call it).
     *
     * @internal
     *
     * @throws InvalidArgumentException when the channel is not a valid {@see TimerChannel} label
     */
    public function markOrigin(?string $channel, bool $serviceAccount): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->channel = $channel === null ? null : TimerChannel::assertValid($channel);
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->serviceAccount = $serviceAccount;

        return $this;
    }

    /**
     * Client API shape. Since 1.11 it also has `billable`, `description`, `readOnly` and `taskVisible`; with
     * `$taskVisible` false the title is `$hiddenTitle` (the translated `reports.task_not_visible` in the client API,
     * {@see self::HIDDEN_TASK_TITLE} by default): imported entries of a task the owner cannot see. Since 1.12 the
     * `description` of such an entry is null too (it is copied from the source and may repeat task content). The
     * external identity is never exposed. Since 1.15 an ownerless entry also has `person` (`name`, `anonymised`; the key
     * is absent for every entry with a user, and the person reference is never exposed).
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $taskVisible = true, string $hiddenTitle = self::HIDDEN_TASK_TITLE): array
    {
        $array = [
            'id'              => $this->id,
            'taskId'          => $this->taskId ?? '',
            'taskTitle'       => $taskVisible ? $this->taskTitleSnapshot : $hiddenTitle,
            'boardId'         => $this->boardIdSnapshot,
            'startedAt'       => $this->startedAt->format(DATE_ATOM),
            'endedAt'         => $this->endedAt->format(DATE_ATOM),
            'durationSeconds' => $this->durationSeconds,
            'source'          => $this->source->value,
            'metadata'        => $this->metadata,
            'billable'        => $this->billable,
            'description'     => $taskVisible ? $this->description : null,
            'readOnly'        => $this->isReadOnly(),
            'taskVisible'     => $taskVisible,
            // Since 1.13: tenant scope (null = unassigned).
            'scopeKey' => $this->scopeKey,
            // Since 1.25.0: the channel (null outside HostTimerApi / host manual entries) and the agent mark.
            'channel'        => $this->channel,
            'serviceAccount' => $this->serviceAccount,
            // Since 2.5.0: the void and correction marks (always present).
            'voided'          => $this->isVoided(),
            'voidedAt'        => $this->voidedAt?->format(DATE_ATOM),
            'voidReason'      => $this->voidReason,
            'corrected'       => $this->isCorrected(),
            'correctedAt'     => $this->correctedAt?->format(DATE_ATOM),
            'correctionCount' => $this->correctionCount,
        ];
        // Since 1.36.0: an entry without a task has taskId '' (the type clients know) and this key; others are unchanged.
        if ($this->taskId === null) {
            $array['withoutTask'] = true;
        }
        if ($this->user === null) {
            $array['person'] = ['name' => $this->personNameSnapshot, 'anonymised' => $this->anonymisedAt instanceof DateTimeImmutable];
        }

        return $array;
    }
}
