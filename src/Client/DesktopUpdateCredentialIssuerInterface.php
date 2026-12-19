<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Dto\IssuedUpdateCredential;
use Throwable;

/**
 * Since 2.12.0: issues the desktop update credential ({@see DesktopUpdateCredentials}) for a host-owned desktop sign-in
 * route (a browser code + PKCE exchange, an in-app sign-in form, ...) that issues the desktop's `time` session token
 * through the bundle. Call it right after that token is issued, with the credential the client presents in the request
 * body (`update_credential`), and add the result to the answer ({@see IssuedUpdateCredential::addTo()}).
 *
 * Same rules as the bundle's own `POST login` and `POST device/token`: the device's previous credential and the presented
 * one (when it is the same person's) are rotated, the person's oldest beyond `max_per_user` are evicted, in one unit that
 * locks the session row first and then the device's rows. No credential for an account the user checker refuses.
 *
 * Pass **only the plain token you just issued** for this sign-in (never a token taken from the request), and call it
 * **after your own transaction committed**: inside an open transaction a storage failure is rethrown (so your rollback
 * is not hidden) instead of answering null. Stateless (FrankenPHP worker mode, kernel reset false).
 */
interface DesktopUpdateCredentialIssuerInterface
{
    /**
     * The new update credential of the session's device, shown once; null when the feature is off, the session is
     * unknown, expired, not a `time` session or not a desktop's, was revoked meanwhile, its account is refused by the
     * user checker, or the issue failed on a storage conflict outside a transaction of yours (logged, nothing committed:
     * answer the sign-in without it).
     *
     * @param string $plainSessionToken The desktop `time` session token this sign-in just issued (plain, as returned to the client); only that one
     * @param string|null $presented The update credential the client holds (`update_credential` of the request body)
     * @param string|null $clientIp The client IP, for the audit (truncated there)
     *
     * @throws Throwable The storage failure, only when called inside an open transaction
     */
    public function issueForSession(string $plainSessionToken, ?string $presented, ?string $clientIp = null): ?IssuedUpdateCredential;
}
