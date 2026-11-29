<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Enum;

use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryIdAccessCheckEvent;

/**
 * Since 2.6.0: which change of an existing entry an `edit` (or `edit_billable`) access check guards, carried by
 * {@see TimeEntryAccessCheckEvent::getChange()} and {@see TimeEntryIdAccessCheckEvent::getChange()} on every channel
 * (client API, host services). Null there means a generic edit check (host code asking `canEditEntry()` /
 * `isEditGranted()` without a kind), as before 2.6.0.
 */
enum TimeEntryChangeKind: string
{
    /** A correction of the start, end, duration, note, description or allocation. */
    case Correct = 'correct';

    /** A change of the `billable` flag. */
    case Billable = 'billable';

    /** A void (the entry is kept and counts in no total). */
    case Void = 'void';

    /** An unvoid (the entry counts again). */
    case Unvoid = 'unvoid';
}
