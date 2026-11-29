<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Revision;

use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Subject\TimeSubjectRef;
use Nowo\TimeTrackBundle\Support\StorageTime;

use function is_string;
use function mb_strlen;

/**
 * Since 2.5.0: the change of one entry in the ChangeSet shape `{field: {from, to}}` (the shape audit logs take), for the
 * revision rows and the correction / void events. Fields: `startedAt`, `endedAt` (RFC 3339, UTC), `durationSeconds`,
 * `note`, `description`, `subject` (`type:id` or null), `activityTypeKey`, `taskId`, and `voided` (booleans). Only the
 * fields that changed are present. A note or description longer than {@see self::TEXT_LIMIT} characters is given as
 * `{"length": N}` instead of its text. Stateless.
 */
final class EntryChangeSet
{
    /** Longest note or description given as text; a longer one is given as its length. */
    public const TEXT_LIMIT = 500;

    /** The fields in their order (a JSON column may store the keys in another order: MySQL sorts them). */
    public const FIELDS = ['startedAt', 'endedAt', 'durationSeconds', 'note', 'description', 'subject', 'activityTypeKey', 'taskId', 'voided'];

    /**
     * A stored change set in the canonical order: the fields in {@see self::FIELDS} order, each `{from, to}`.
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function normalised(array $changes): array
    {
        $ordered = [];
        foreach (self::FIELDS as $field) {
            if (isset($changes[$field])) {
                $ordered[$field] = ['from' => $changes[$field]['from'] ?? null, 'to' => $changes[$field]['to'] ?? null];
            }
        }

        return $ordered;
    }

    /**
     * The fields that differ between the two records of one entry.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function between(TimeEntryRecord $before, TimeEntryRecord $after): array
    {
        $from = self::values($before);
        $to   = self::values($after);
        $set  = [];
        foreach ($from as $field => $value) {
            if ($value !== $to[$field]) {
                $set[$field] = ['from' => self::shown($field, $value), 'to' => self::shown($field, $to[$field])];
            }
        }

        return $set;
    }

    /** Since 2.5.0 (audit ZEL-TT-M2): what an erased note or description value becomes. */
    public const ERASED = ['erased' => true];

    /** The free-text fields. */
    public const TEXT_FIELDS = ['note', 'description'];

    /**
     * The change set with every non-null `note` / `description` value replaced by {@see self::ERASED} (personal-data
     * erasure and anonymisation: the field stays, its text goes).
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function withoutTexts(array $changes): array
    {
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($changes[$field])) {
                $changes[$field] = ['from' => $changes[$field]['from'] === null ? null : self::ERASED, 'to' => $changes[$field]['to'] === null ? null : self::ERASED];
            }
        }

        return $changes;
    }

    /**
     * Since 2.5.0 (audit ZEL-TT-L1, L4): the change set with every non-null `note` / `description` text given as its
     * length only (`{"length": N}`), for viewers who may not read the entry's texts.
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function textsAsLengths(array $changes): array
    {
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($changes[$field])) {
                $changes[$field] = ['from' => self::lengthOf($changes[$field]['from']), 'to' => self::lengthOf($changes[$field]['to'])];
            }
        }

        return $changes;
    }

    /**
     * The change set of a void (`true`) or an unvoid (`false`).
     *
     * @return array<string, array{from: bool, to: bool}>
     */
    public static function voided(bool $voided): array
    {
        return ['voided' => ['from' => !$voided, 'to' => $voided]];
    }

    /**
     * A text value as its length (a string, or an already reduced `{length}`); `{erased}` and null stay.
     */
    private static function lengthOf(mixed $value): mixed
    {
        return is_string($value) ? ['length' => mb_strlen($value)] : $value;
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function values(TimeEntryRecord $record): array
    {
        $entry = $record->entry;

        return [
            'startedAt'       => StorageTime::utc($entry->startedAt),
            'endedAt'         => StorageTime::utc($entry->endedAt),
            'durationSeconds' => $entry->durationSeconds,
            'note'            => $record->note,
            'description'     => $record->description,
            'subject'         => $entry->subject instanceof TimeSubjectRef ? $entry->subject->type . ':' . $entry->subject->id : null,
            'activityTypeKey' => $entry->activityTypeKey,
            'taskId'          => $entry->taskIdOrNull(),
        ];
    }

    /**
     * @return array{length: int}|int|string|null
     */
    private static function shown(string $field, int|string|null $value): int|string|array|null
    {
        if (($field === 'note' || $field === 'description') && is_string($value) && mb_strlen($value) > self::TEXT_LIMIT) {
            return ['length' => mb_strlen($value)];
        }

        return $value;
    }
}
