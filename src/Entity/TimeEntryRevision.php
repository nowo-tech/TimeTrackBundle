<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Entity;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\EntryRevisionKind;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Nowo\TimeTrackBundle\Support\StorageTime;
use Nowo\TimeTrackBundle\ValueObject\Uuid;

use const DATE_ATOM;

/**
 * Since 2.5.0: one immutable revision of a time entry — a correction, a void or an unvoid — with what changed
 * (`changes`, ChangeSet shape `{field: {from, to}}`), who (`actor_ref`, an opaque user id), when, from which channel,
 * the optional reason and the correlation id of the request. Numbered per entry (`seq` 1, 2, …), so one ordered
 * timeline covers every change. The bundle never updates or deletes these rows: personal-data erasure only clears the
 * actor (`actor_ref` null, `actor_erased` true); the rows go only with their entry (retention purge, `ON DELETE CASCADE`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'time_track_entry_revisions')]
#[ORM\UniqueConstraint(name: 'uniq_time_track_entry_revisions_seq', columns: ['entry_id', 'seq'])]
#[ORM\Index(name: 'idx_time_track_entry_revisions_actor', columns: ['actor_ref'])]
class TimeEntryRevision
{
    /** Longest reason, in characters. */
    public const REASON_MAX_LENGTH = 255;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'occurred_at', type: 'datetime_immutable')]
    private DateTimeImmutable $occurredAt;

    #[ORM\Column(name: 'actor_erased', type: 'boolean', options: ['default' => false])]
    private bool $actorErased = false;

    /**
     * Builds the row.
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: TimeEntry::class)]
        #[ORM\JoinColumn(name: 'entry_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private TimeEntry $entry,
        #[ORM\Column(type: 'integer')]
        private int $seq,
        #[ORM\Column(type: 'string', length: 16, enumType: EntryRevisionKind::class)]
        private EntryRevisionKind $kind,
        /** @var array<string, array{from: mixed, to: mixed}> */
        #[ORM\Column(type: 'json')]
        private array $changes,
        #[ORM\Column(name: 'actor_ref', type: 'string', length: 64, nullable: true)]
        private ?string $actorRef,
        #[ORM\Column(type: 'string', length: 16, enumType: EntryChangeChannel::class)]
        private EntryChangeChannel $channel,
        DateTimeInterface $occurredAt,
        #[ORM\Column(type: 'string', length: 255, nullable: true)]
        private ?string $reason = null,
        #[ORM\Column(name: 'correlation_id', type: 'string', length: 64, nullable: true)]
        private ?string $correlationId = null,
    ) {
        $this->id         = Uuid::generateV7()->toString();
        $this->occurredAt = StorageTime::normalize($occurredAt);
    }

    /** Row id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The entry. */
    public function getEntry(): TimeEntry
    {
        return $this->entry;
    }

    /** Position in the entry's timeline (1, 2, …). */
    public function getSeq(): int
    {
        return $this->seq;
    }

    /** What happened. */
    public function getKind(): EntryRevisionKind
    {
        return $this->kind;
    }

    /**
     * What changed, `{field: {from, to}}`.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function getChanges(): array
    {
        // In the canonical order whatever the database kept (MySQL sorts JSON object keys).
        return EntryChangeSet::normalised($this->changes);
    }

    /** Opaque id of who made the change (null = erased or system). */
    public function getActorRef(): ?string
    {
        return $this->actorRef;
    }

    /** Whether personal-data erasure cleared the actor. */
    public function isActorErased(): bool
    {
        return $this->actorErased;
    }

    /** Channel. */
    public function getChannel(): EntryChangeChannel
    {
        return $this->channel;
    }

    /** Reason given (plain text). */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** Correlation id of the request, message or command (null = none). */
    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    /** Server time of the change. */
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * Client API and history shape.
     *
     * @return array{seq: int, kind: string, changes: array<string, array{from: mixed, to: mixed}>, actorId: string|null, actorErased: bool, channel: string, reason: string|null, correlationId: string|null, occurredAt: string}
     */
    public function toArray(): array
    {
        return [
            'seq'           => $this->seq,
            'kind'          => $this->kind->value,
            'changes'       => $this->getChanges(),
            'actorId'       => $this->actorRef,
            'actorErased'   => $this->actorErased,
            'channel'       => $this->channel->value,
            'reason'        => $this->reason,
            'correlationId' => $this->correlationId,
            'occurredAt'    => $this->occurredAt->format(DATE_ATOM),
        ];
    }
}
