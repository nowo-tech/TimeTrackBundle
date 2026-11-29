<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Exception;

use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryDeletionService;
use RuntimeException;

/**
 * Since 2.5.0: {@see TimeEntryDeletionService} refused to delete an entry. The message is the stable code: `not_found`
 * (no such entry, another user's on the owner path, or a store that cannot delete by id), `timer_running` (the id is the
 * caller's running timer, which has no entry yet: stop it first), `read_only` (an imported entry), `anonymised` (an
 * anonymised or ownerless entry), `forbidden` (the grant of {@see TeamAccessGuard::isDeleteGranted()} said no).
 * Period locks are {@see PeriodWriteRefusedException} (409).
 */
final class TimeEntryDeletionRefusedException extends RuntimeException
{
    public const NOT_FOUND     = 'not_found';
    public const TIMER_RUNNING = 'timer_running';
    public const READ_ONLY     = 'read_only';
    public const ANONYMISED    = 'anonymised';
    public const FORBIDDEN     = 'forbidden';

    /**
     * @param string $errorCode One of the class constants
     */
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }

    /**
     * HTTP status of the client API answer: 404 (not found), 403 (forbidden) or 409 (running timer, read-only or
     * anonymised entry).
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
