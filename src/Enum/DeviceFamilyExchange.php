<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Enum;

use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;

/**
 * Since 2.13.0: what the device token exchange (`POST device/exchange`, {@see DeviceFamilyExchangeService}) may give of
 * one scope family ({@see DeviceScopeFamily::$exchange}, option `exchange` of
 * `client_api.device_flow.scope_families.<key>`). The device flow, where the person approves, is not concerned.
 */
enum DeviceFamilyExchange: string
{
    /** Every scope of the family (the default, the behaviour up to 2.12). */
    case Allowed = 'allowed';

    /** Only the scopes named ({@see DeviceScopeFamily::$exchangeScopes}, option `exchange_scopes`). */
    case Limited = 'limited';

    /** Nothing: every device needs an approval by the person. */
    case Denied = 'denied';
}
