<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Dto;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Enum\ClientType;

/**
 * Since 2.12.0: what {@see ClientApiGuard::authenticateUpdater()} lets the host's desktop updater route know about an
 * authenticated caller — how it authenticated and its client type. Never a user id, an identifier, a name, a token, a
 * hash or a device key: the updater answer needs none of them. Built per request and never kept.
 */
final readonly class ClientUpdaterAccess
{
    /** A session token of any registered scope family (the checks of `ClientApiGuard::authenticateAnyFamily()`). */
    public const VIA_SESSION = 'session';

    /** A desktop update credential (signed out, or the session expired). */
    public const VIA_UPDATE_CREDENTIAL = 'update_credential';

    /**
     * @param string $via {@see self::VIA_SESSION} or {@see self::VIA_UPDATE_CREDENTIAL}
     * @param ClientType $clientType The client the credential was issued to (always `desktop` for an update credential)
     */
    public function __construct(
        public string $via,
        public ClientType $clientType,
    ) {
    }

    /**
     * Whether the caller authenticated with a desktop update credential.
     */
    public function isUpdateCredential(): bool
    {
        return $this->via === self::VIA_UPDATE_CREDENTIAL;
    }
}
