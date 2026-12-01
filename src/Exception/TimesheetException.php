<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Exception;

use RuntimeException;
use Throwable;

/**
 * Since 1.13: a timesheet action was refused, with a stable client error code and its HTTP status:
 * `not_found` (404, also for other users' timesheets: no existence oracle), `invalid_transition`, `timer_running`,
 * `not_started`, `not_ended`, `stale` (the entries changed since submit), `conflict` (a concurrent change won) — 409 —
 * `comment_required` and (since 2.8.0) `reason_required` (422) and `invalid_request` (400, an invalid or forged form). The message carries no personal data.
 */
final class TimesheetException extends RuntimeException
{
    /** Status of each code. */
    public const STATUS = [
        'not_found'          => 404,
        'invalid_transition' => 409,
        'timer_running'      => 409,
        'not_started'        => 409,
        'not_ended'          => 409,
        'stale'              => 409,
        'conflict'           => 409,
        'comment_required'   => 422,
        // Since 2.8.0 (TT-2): a withdraw reason is required (`timesheets.withdraw_reason`) or out of 10–1000 characters.
        'reason_required' => 422,
        'invalid_request' => 400,
    ];

    /**
     * Creates the exception for a code of {@see self::STATUS}.
     */
    public function __construct(private readonly string $errorCode, ?Throwable $previous = null)
    {
        parent::__construct('Timesheet action refused: ' . $errorCode . '.', 0, $previous);
    }

    /**
     * Stable error code.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * HTTP status of the code.
     */
    public function httpStatus(): int
    {
        return self::STATUS[$this->errorCode] ?? 409;
    }
}
