<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Exception;

use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use RuntimeException;

/**
 * Since 2.5.0: {@see TimeEntryVoidService} refused to void or unvoid an entry. The message is the stable code:
 * `not_found` (no such entry, or another user's on the owner path), `timer_running` (the id is the caller's running timer,
 * which has no entry yet: stop it first), `read_only` (an imported entry), `anonymised` (an anonymised or ownerless
 * entry), `forbidden` (the edit grant said no), `already_voided`, `not_voided`, `overlap` (unvoiding would overlap
 * another counting entry or the running timer). Period locks are {@see PeriodWriteRefusedException} (409); since 2.9.0
 * an ownerless imported entry (no owner whose timesheet could be named) in a locked or submitted period is
 * `period_locked` (409). Since 2.9.0 `read_only` is an imported entry while `imports.voidable` is off.
 */
final class TimeEntryVoidRefusedException extends RuntimeException
{
    public const NOT_FOUND      = 'not_found';
    public const TIMER_RUNNING  = 'timer_running';
    public const READ_ONLY      = 'read_only';
    public const ANONYMISED     = 'anonymised';
    public const FORBIDDEN      = 'forbidden';
    public const ALREADY_VOIDED = 'already_voided';
    public const NOT_VOIDED     = 'not_voided';
    public const OVERLAP        = 'overlap';

    /** Since 2.9.0: an ownerless imported entry in a locked or submitted period (409). */
    public const PERIOD_LOCKED = 'period_locked';

    /**
     * @param string $errorCode One of the class constants
     */
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }

    /**
     * HTTP status of the client API answer: 404 (not found), 403 (forbidden) or 409 (every other refusal).
     */
    public function httpStatus(): int
    {
        return match ($this->errorCode) {
            self::NOT_FOUND => 404,
            self::FORBIDDEN => 403,
            default         => 409,
        };
    }
}
