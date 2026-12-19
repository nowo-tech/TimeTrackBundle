<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Query\ClientSessionView;

/**
 * Since 2.12.0: optional host check of a desktop update credential ({@see DesktopUpdateCredentials}), asked on **every**
 * request of the host's updater route that presents one ({@see ClientApiGuard::authenticateUpdater()}), after the user
 * checker. Return false when the person may no longer update (for example the user is inactive or the device was removed
 * from the account): the request answers `401 invalid_token`. {@see ClientCredentialStateInterface} is never asked for an
 * update credential (it must survive the host dropping the sign-in's per-family credential), so a host that disables
 * people or revokes access only through that port must implement this one, or call
 * {@see ClientTokenRevoker::revokeByCredential()} / {@see ClientTokenRevoker::revokeAllForUser()}: otherwise update
 * credentials keep working up to their ttl.
 *
 * Keep it stateless (FrankenPHP worker mode, kernel reset false) and cheap; never log what it is given. Configure it with
 * `client_api.update_credential.state`. Default: {@see AllowAllUpdateCredentialState}.
 */
interface UpdateCredentialStateInterface
{
    /**
     * Whether the update credential may still open the updater route.
     *
     * @param ClientSessionView $credential The credential's row, without its hash: `id`, `ownerId`, `deviceKey`, `clientName`, `createdAt`, `lastUsedAt`, `expiresAt`, `credentialId` (the sign-in's; `scopeFamily` is `desktop_update`)
     */
    public function isActive(ClientSessionView $credential): bool;
}
