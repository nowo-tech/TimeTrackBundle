<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Event;

use Nowo\TimeTrackBundle\Import\ImportedTimeEntryCriteria;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Since 2.9.0 (audit ZHK-L3, {@see TimeTrackEvents::IMPORTED_TIME_ENTRIES_VOID_ACCESS_CHECK}): whether the actor may void
 * (or unvoid) in bulk the imported entries of a criteria ({@see ImportedTimeEntryVoidService}). **Denied by default**: the
 * bundle grants nothing, a host listener grants after its own check (e.g. "manager of this board / person in this
 * tenant"). Dispatched once per call — each call handles one batch — before anything is read; without a grant the call is
 * refused (`TimeEntryVoidRefusedException::FORBIDDEN`) with nothing written. Framework-free (REQ-ARCH-001 rule 3): the
 * actor is a {@see TimeTrackUserRef}.
 */
final class ImportedTimeEntriesVoidAccessCheckEvent extends Event
{
    /** The direction of {@see ImportedTimeEntryVoidService::voidImported()}. */
    public const DIRECTION_VOID = 'void';

    /** The direction of {@see ImportedTimeEntryVoidService::unvoidImported()}. */
    public const DIRECTION_UNVOID = 'unvoid';

    private bool $granted = false;

    /**
     * @param TimeTrackUserRef $actorRef The user asking
     * @param string $actorId Its id
     * @param ImportedTimeEntryCriteria $criteria The entries targeted
     * @param string $direction {@see self::DIRECTION_VOID} or {@see self::DIRECTION_UNVOID}
     */
    public function __construct(
        public readonly TimeTrackUserRef $actorRef,
        public readonly string $actorId,
        public readonly ImportedTimeEntryCriteria $criteria,
        public readonly string $direction,
    ) {
    }

    /**
     * Current decision (false until a listener grants).
     */
    public function isGranted(): bool
    {
        return $this->granted;
    }

    /**
     * Grants the bulk call.
     */
    public function grant(): void
    {
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->granted = true;
    }

    /**
     * Denies the bulk call (a later listener may still grant; the last decision wins).
     */
    public function deny(): void
    {
        // @igor-ignore - Request-scoped Event DTO; not a shared worker service.
        $this->granted = false;
    }
}
