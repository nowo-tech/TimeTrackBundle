<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Exception;

use RuntimeException;

/**
 * Since 2.14.0: the families of a device request that need the person's confirmation changed since the approval page was
 * shown (the host changed a family's exchange setting). Nothing was decided: show the request again.
 */
final class DeviceConfirmationsChangedException extends RuntimeException
{
    /**
     * Creates the exception (a fixed message: no code, no user).
     */
    public function __construct()
    {
        parent::__construct('The families to confirm changed since the device request was shown.');
    }
}
