<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Dto\BackdateLimits;

use function array_unique;
use function array_values;
use function max;
use function min;

/**
 * Instance settings of the client API read on each request through {@see ClientApiSettingsProviderInterface}.
 */
final readonly class ClientApiSettings
{
    /** @var list<string> */
    public array $allowedOrigins;

    /** Rate limit window in seconds (at least 1). */
    public int $windowSeconds;

    /** Limits of client-supplied start / end times (since 1.10, clamped into range). */
    public BackdateLimits $backdate;

    /** Instance idle-check settings (since 1.10, clamped into range). */
    public IdleCheckSettings $idleCheck;

    /** Since 2.7.0: sliding idle window of a client token in seconds (at least 60, at most the absolute cap); used only with {@see self::$sessionSliding}. */
    public int $sessionIdleTtlSeconds;

    /** Since 2.7.0: absolute lifetime cap of a client token after its issue time in seconds (at least 60). */
    public int $sessionAbsoluteTtlSeconds;

    /** Since 2.7.0: default idle window (30 days). */
    public const SESSION_IDLE_TTL = 2_592_000;

    /** Since 2.7.0: default absolute cap (90 days). */
    public const SESSION_ABSOLUTE_TTL = 7_776_000;

    /** Since 2.7.0: the smallest idle window or absolute cap accepted. */
    public const SESSION_TTL_MIN = 60;

    /** Since 2.7.0 (audit ZFZ-L5): the largest token lifetime, idle window or absolute cap used (10 years). */
    public const SESSION_TTL_MAX = 315_360_000;

    /**
     * @param list<string> $allowedOrigins Exact CORS origins (`chrome-extension://<id>`, `moz-extension://<uuid>`, `extension://<id>`); no wildcard
     * @param int $perTokenLimit Requests per token per window (0 = off)
     * @param int $perIpLimit Requests per client IP per window on every API route (0 = off)
     * @param int $deviceIpLimit Requests per client IP per window on `device/code` and `device/token` (0 = off)
     * @param int $windowSeconds Rate limit window in seconds
     * @param bool $allowTauriWebviewOrigins @deprecated since 2.0, ignored: the client API no longer allows the Tauri webview origins; removed in 3.0
     * @param int $backdateMaxSeconds How far back `startedAt` may go, 0..86400 (0 = off; since 1.10)
     * @param int $clockSkewSeconds Future tolerance of `startedAt` / `endedAt` read as now, 0..900 (since 1.10)
     * @param bool $allowIdleReassign Accept `timer/discard-idle` action `reassign` (since 1.10)
     * @param bool $idleCheckEnabled Clients ask the user about idle time (since 1.10)
     * @param int $idleCheckThresholdMinutes Idle minutes before the client asks, 5..60 (since 1.10)
     * @param int $idleCheckAnswerTimeoutMinutes Minutes the idle prompt waits for an answer, 1..30 (since 1.10)
     * @param bool $idleCheckUserCanDisable Whether users may turn the idle check off in the client (since 1.10.1)
     * @param int $sessionIdleTtlSeconds Since 2.7.0: sliding idle window of a client token (clamped to 60..absolute cap; a provider is never trusted)
     * @param int $sessionAbsoluteTtlSeconds Since 2.7.0: absolute cap after the issue time (60 s to 10 years)
     * @param bool $sessionSliding Since 2.7.0 (owner decision after audit ZFZ): whether used tokens slide (default off: the 2.6 fixed expiry)
     */
    public function __construct(
        array $allowedOrigins = [],
        public int $perTokenLimit = 60,
        public int $perIpLimit = 300,
        public int $deviceIpLimit = 30,
        int $windowSeconds = 60,
        public bool $allowTauriWebviewOrigins = false,
        int $backdateMaxSeconds = BackdateLimits::MAX_SECONDS,
        int $clockSkewSeconds = 120,
        public bool $allowIdleReassign = true,
        bool $idleCheckEnabled = true,
        int $idleCheckThresholdMinutes = 10,
        int $idleCheckAnswerTimeoutMinutes = 5,
        bool $idleCheckUserCanDisable = false,
        int $sessionIdleTtlSeconds = self::SESSION_IDLE_TTL,
        int $sessionAbsoluteTtlSeconds = self::SESSION_ABSOLUTE_TTL,
        public bool $sessionSliding = false,
    ) {
        $this->allowedOrigins = array_values(array_unique($allowedOrigins));
        $this->windowSeconds  = max(1, $windowSeconds);
        $this->backdate       = new BackdateLimits($backdateMaxSeconds, $clockSkewSeconds);
        $this->idleCheck      = new IdleCheckSettings($idleCheckEnabled, $idleCheckThresholdMinutes, $idleCheckAnswerTimeoutMinutes, $idleCheckUserCanDisable);
        // Since 2.7.0 (REQ-RUNTIME-004 rule 9): an idle window above the cap fails closed to the cap (the shorter value).
        $this->sessionAbsoluteTtlSeconds = self::clampTtl($sessionAbsoluteTtlSeconds);
        $this->sessionIdleTtlSeconds     = min($this->sessionAbsoluteTtlSeconds, self::clampTtl($sessionIdleTtlSeconds));
    }

    /**
     * Since 2.7.0: a lifetime in seconds clamped to 60 s .. 10 years (audit ZFZ-L5: no date overflow).
     */
    public static function clampTtl(int $seconds): int
    {
        return min(self::SESSION_TTL_MAX, max(self::SESSION_TTL_MIN, $seconds));
    }
}
