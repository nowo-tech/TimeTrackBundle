<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Exception;

use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use RuntimeException;

/**
 * Since 2.9.0: the device token exchange ({@see DeviceFamilyExchangeService}) refused the whole call (nothing minted,
 * nothing revoked). The code is the API error code; {@see self::$retryAfter} is set for the two refusals a client may
 * retry later.
 */
final class DeviceExchangeRefusedException extends RuntimeException
{
    /** 403: the token's client is not a device-flow client allowed to exchange (`client_api.device_flow.exchange.client_types`). */
    public const FORBIDDEN = 'exchange_forbidden';

    /** 409: another exchange of the same token is running or ran within `replay_window_seconds`. */
    public const IN_PROGRESS = 'exchange_in_progress';

    /** 429: the token used up its exchanges of the window (`rate_limit` per `rate_limit_window_seconds`). */
    public const RATE_LIMITED = 'rate_limited';

    /** 401: the token was revoked or expired while the exchange ran. */
    public const INVALID_TOKEN = 'invalid_token';

    /**
     * @param string $error One of the constants
     * @param int $retryAfter Seconds until a retry may succeed (409 and 429; 0 otherwise)
     */
    public function __construct(public readonly string $error, public readonly int $retryAfter = 0)
    {
        parent::__construct('Device token exchange refused: ' . $error . '.');
    }
}
