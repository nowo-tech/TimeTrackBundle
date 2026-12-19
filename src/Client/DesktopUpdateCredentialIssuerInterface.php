<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Dto\IssuedUpdateCredential;

/**
 * Since 2.12.0: issues the desktop update credential ({@see DesktopUpdateCredentials}) for a host-owned desktop sign-in
 * route (a browser code + PKCE exchange, an in-app sign-in form, ...) that issues the desktop's `time` session token
 * through the bundle. Call it right after that token is issued, with the credential the client presents in the request
 * body (`update_credential`), and add the result to the answer ({@see IssuedUpdateCredential::addTo()}).
 *
 * Same rules as the bundle's own `POST login` and `POST device/token`: the device's previous credential and the presented
 * one (when it is the same person's) are rotated, the person's oldest beyond `max_per_user` are evicted, in one unit that
 * locks the session row first and then the device's rows. Stateless (FrankenPHP worker mode, kernel reset false).
 */
interface DesktopUpdateCredentialIssuerInterface
{
    /**
     * The new update credential of the session's device, shown once; null when the feature is off, the session is
     * unknown, expired, not a `time` session or not a desktop's, was revoked meanwhile, or the issue failed on a storage
     * conflict (logged, nothing committed: answer the sign-in without it).
     *
     * @param string $plainSessionToken The desktop `time` session token just issued (plain, as returned to the client)
     * @param string|null $presented The update credential the client holds (`update_credential` of the request body)
     * @param string|null $clientIp The client IP, for the audit (truncated there)
     */
    public function issueForSession(string $plainSessionToken, ?string $presented, ?string $clientIp = null): ?IssuedUpdateCredential;
}
