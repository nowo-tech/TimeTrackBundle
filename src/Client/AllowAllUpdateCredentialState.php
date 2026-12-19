<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Query\ClientSessionView;

/**
 * Since 2.12.0: default {@see UpdateCredentialStateInterface}: an update credential is valid until it expires or is
 * revoked (the user checker still runs on every use).
 */
final readonly class AllowAllUpdateCredentialState implements UpdateCredentialStateInterface
{
    /**
     * Always true.
     */
    public function isActive(ClientSessionView $credential): bool
    {
        return true;
    }
}
