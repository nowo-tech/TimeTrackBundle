<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;

/**
 * Since 2.12.0 (audit ZNE-L1): optional store capability on top of {@see DeviceClientTokenRepositoryInterface} — one
 * person's desktop update credentials, so an issue can delete the oldest beyond `client_api.update_credential.max_per_user`.
 * A store without it issues without the cap. The Doctrine store implements it.
 */
interface UpdateCredentialClientTokenRepositoryInterface extends DeviceClientTokenRepositoryInterface
{
    /**
     * The person's rows of the {@see DesktopUpdateCredentials::FAMILY} family (expired ones included), newest first;
     * scalars only, never the hash.
     *
     * @return list<ClientSessionRecord>
     */
    public function findUpdateCredentials(string $ownerId): array;
}
