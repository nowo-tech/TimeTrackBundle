<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Access;

use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;

/**
 * Since 2.6.0: the answer of {@see TeamAccessGuard::editGrant()} — whether the edit is granted and, for a correction,
 * the oldest new start a listener allowed ({@see TimeEntryAccessCheckEvent::setMaxAgeDays()}; null = no listener said,
 * the bundle's `manual_entries.max_age_days` applies). Immutable; built per call.
 */
final readonly class TimeEntryEditGrant
{
    /**
     * @param bool $granted Whether the edit is granted (period lock not included)
     * @param int|null $maxAgeDays The correction window a listener answered, in days (null = none)
     */
    public function __construct(
        public bool $granted,
        public ?int $maxAgeDays = null,
    ) {
    }
}
