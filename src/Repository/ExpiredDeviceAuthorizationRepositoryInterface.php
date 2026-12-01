<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;

/**
 * Since 2.7.0 (audit ZFZ-L4): the expired requests that were approved but never (or not fully) exchanged, so the host
 * credentials minted for them can be revoked before they are purged. Kept apart from
 * {@see DeviceAuthorizationRepositoryInterface} so host stores keep compiling; without it nothing is revoked at purge.
 */
interface ExpiredDeviceAuthorizationRepositoryInterface
{
    /**
     * Expired requests in the approved state, oldest first, at most `$limit`.
     *
     * @return list<DeviceAuthorization>
     */
    public function findExpiredApproved(int $limit = 500): array;
}
