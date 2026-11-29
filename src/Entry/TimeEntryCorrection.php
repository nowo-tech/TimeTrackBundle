<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Entry;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Subject\TimeAllocationPatch;
use Nowo\TimeTrackBundle\Support\NoteSanitizer;

use function mb_strlen;

/**
 * Since 1.40.0: what {@see TimeEntryOperationsInterface::correct()} changes on an entry. Every part is optional: a null
 * time keeps the stored one, a null duration keeps the stored duration when the times do not change and becomes the new
 * span when they do, and the metadata is a patch (a key set to null is removed; keys not listed are kept).
 *
 * The `note` key is the person's note (cleaned and cut to {@see NoteSanitizer::MAX_LENGTH} characters like every note;
 * an empty note removes it). The `closed_by` key is the bundle's own timer mark and cannot be set. Since 1.40.1 a patch
 * holds at most {@see EntryMetadataRules::MAX_KEYS} keys, and the stored metadata after it at most that many keys and
 * {@see EntryMetadataRules::MAX_ENCODED_BYTES} bytes (`metadata_too_large`).
 *
 * Since 1.40.1 (audit ZAN-2) a new start may be at most `$maxAgeDays` days old (null = `manual_entries.max_age_days`),
 * like a manual entry. Since 2.6.0 (audit ZER-TT-L1) the entry's current start must be within that age too whenever the
 * times, the duration or the allocation change; a text-only fix (note, description, other metadata) of an old entry is
 * never refused for its age. Precedence: this value, else a window an `edit` listener set for the client API, else
 * `manual_entries.max_age_days`.
 *
 * Since 2.1.0 (Beacon spec 256) `$allocation` changes the subject and the activity type (tri-state: keep, set, clear;
 * null = keep).
 *
 * Since 2.5.0 the correction may set the free-text `description` ({@see self::withDescription()}; cleaned and cut like
 * a note, blank = none) and says who made it and how, for the revision row and the event: `$channel` (default `web`:
 * pass `mcp`, `cli`, … from other paths), `$actorId` (null = the owner), an optional `$reason` (plain text, at most
 * {@see TimeEntryRevision::REASON_MAX_LENGTH} characters after cleaning). Immutable; built per call.
 */
final readonly class TimeEntryCorrection
{
    /** Metadata keys: a lower-case letter, then up to 63 lower-case letters, digits or underscores. */
    public const METADATA_KEY_PATTERN = EntryMetadataRules::KEY_PATTERN;

    /** Longest string value of a metadata key, in bytes (the note is cut to its own limit). */
    public const METADATA_VALUE_MAX_BYTES = EntryMetadataRules::VALUE_MAX_BYTES;

    /** Metadata keys a correction may not set or remove. */
    public const RESERVED_METADATA_KEYS = EntryMetadataRules::RESERVED_KEYS;

    /**
     * @param DateTimeImmutable|null $startedAt The new start (null = unchanged)
     * @param DateTimeImmutable|null $endedAt The new end (null = unchanged)
     * @param int|null $durationSeconds The new tracked duration, 1 to the span in seconds (null = see the class comment)
     * @param array<string, scalar|null> $metadata Metadata patch: key => new value, null removes the key
     * @param int|null $maxAgeDays Since 1.40.1: oldest allowed new start in days, 0 to {@see EntryMetadataRules::MAX_AGE_DAYS_CAP}
     *                             (null = `manual_entries.max_age_days`)
     * @param TimeAllocationPatch|null $allocation Since 2.1.0: the subject and activity type change (null = keep both)
     * @param string|null $description Since 2.5.0: the new description (with `$changesDescription`)
     * @param bool $changesDescription Since 2.5.0: whether `$description` is set (false = keep the stored one)
     * @param EntryChangeChannel $channel Since 2.5.0: where the correction comes from
     * @param string|null $actorId Since 2.5.0: who corrects (null = the owner)
     * @param string|null $reason Since 2.5.0: why (plain text; cleaned, blank = none)
     *
     * @throws InvalidArgumentException When the duration is not positive, the allowed age is out of range, or a metadata
     *                                  key or value is not accepted
     */
    public function __construct(
        public ?DateTimeImmutable $startedAt = null,
        public ?DateTimeImmutable $endedAt = null,
        public ?int $durationSeconds = null,
        public array $metadata = [],
        public ?int $maxAgeDays = null,
        public ?TimeAllocationPatch $allocation = null,
        public ?string $description = null,
        public bool $changesDescription = false,
        public EntryChangeChannel $channel = EntryChangeChannel::Web,
        public ?string $actorId = null,
        public ?string $reason = null,
    ) {
        if ($durationSeconds !== null && $durationSeconds < 1) {
            throw new InvalidArgumentException('A corrected duration must be at least one second.');
        }
        EntryMetadataRules::assertMaxAgeDays($maxAgeDays, 'a correction');
        EntryMetadataRules::assertValid($metadata, true, 'a correction');
        if ($reason !== null && mb_strlen(NoteSanitizer::clean($reason)) > TimeEntryRevision::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('A correction reason is at most 255 characters.');
        }
    }

    /**
     * A correction of the times only (the duration becomes the new span).
     */
    public static function times(DateTimeImmutable $startedAt, DateTimeImmutable $endedAt): self
    {
        return new self($startedAt, $endedAt);
    }

    /**
     * This correction with the person's note set (null or blank removes it).
     */
    public function withNote(?string $note): self
    {
        return new self($this->startedAt, $this->endedAt, $this->durationSeconds, ['note' => $note] + $this->metadata, $this->maxAgeDays, $this->allocation, $this->description, $this->changesDescription, $this->channel, $this->actorId, $this->reason);
    }

    /**
     * Since 2.1.0: this correction with an allocation change.
     */
    public function withAllocation(TimeAllocationPatch $allocation): self
    {
        return new self($this->startedAt, $this->endedAt, $this->durationSeconds, $this->metadata, $this->maxAgeDays, $allocation, $this->description, $this->changesDescription, $this->channel, $this->actorId, $this->reason);
    }

    /**
     * Since 2.5.0: this correction with the description set (null or blank removes it).
     */
    public function withDescription(?string $description): self
    {
        return new self($this->startedAt, $this->endedAt, $this->durationSeconds, $this->metadata, $this->maxAgeDays, $this->allocation, $description, true, $this->channel, $this->actorId, $this->reason);
    }

    /**
     * Since 2.6.0: this correction with another allowed age of the new start (null = `manual_entries.max_age_days`).
     *
     * @throws InvalidArgumentException When it is out of range
     */
    public function withMaxAgeDays(?int $maxAgeDays): self
    {
        return new self($this->startedAt, $this->endedAt, $this->durationSeconds, $this->metadata, $maxAgeDays, $this->allocation, $this->description, $this->changesDescription, $this->channel, $this->actorId, $this->reason);
    }

    /**
     * Since 2.5.0: this correction made by `$actorId` (null = the owner) through `$channel`, with an optional reason.
     */
    public function by(EntryChangeChannel $channel, ?string $actorId = null, ?string $reason = null): self
    {
        return new self($this->startedAt, $this->endedAt, $this->durationSeconds, $this->metadata, $this->maxAgeDays, $this->allocation, $this->description, $this->changesDescription, $channel, $actorId, $reason);
    }

    /**
     * Since 2.5.0: the cleaned reason (null when blank).
     */
    public function cleanReason(): ?string
    {
        return $this->reason === null ? null : NoteSanitizer::cleanAndCut($this->reason);
    }

    /**
     * Since 2.1.0: a correction of the subject and activity type only.
     */
    public static function allocation(TimeAllocationPatch $allocation): self
    {
        return new self(allocation: $allocation);
    }
}
