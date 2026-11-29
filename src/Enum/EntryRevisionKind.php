<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Enum;

/**
 * Since 2.5.0: what one revision of an entry records (`time_track_entry_revisions.kind`).
 */
enum EntryRevisionKind: string
{
    case Corrected = 'corrected';
    case Voided    = 'voided';
    case Unvoided  = 'unvoided';
}
