<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

/**
 * Since 2.18.0 (Beacon #797, contract C-6): host port that answers, on **every** request of a `time` token, which of the
 * scopes the person approved they may still hold now (the same checks as the web). The bundle works out the token's
 * effective scopes from it: *approved ∩ your answer*; when no time-data scope is left, a `desktop` token keeps only
 * `identity:read` (the identity routes), never an empty list. So a member who loses time tracking drops to the identity
 * routes on the next request, and a role gained later never adds a scope the person did not approve.
 *
 * Asked only while `client_api.identity_scope.enabled` is true; the default {@see AllowAllClientEffectiveScopes} keeps
 * every approved scope (the behaviour up to 2.17). Alias the interface to your service to replace it.
 *
 * The answer is cut down to the approved scopes (anything else is ignored: it never adds a scope). An exception is
 * treated as "no time-data scope left" (fail closed) and logged with its class only. Must be read-only and cheap (one
 * call per time request): no writes, no locking reads. Keep no request, user or tenant data in the service between calls
 * (FrankenPHP worker mode, kernel reset false).
 */
interface ClientEffectiveScopesInterface
{
    /**
     * The approved scopes the person may hold now.
     *
     * @param string $userId The person's id (the string form of `getId()`, as in the bundle's `user_id` columns)
     * @param string $clientType The token's client type (`desktop`, `extension`, `web`)
     * @param list<string> $approvedScopes The scope values stored on the token when the person approved it
     *
     * @return list<string> The scopes still allowed (a subset of `$approvedScopes`; other values are ignored)
     */
    public function effectiveScopes(string $userId, string $clientType, array $approvedScopes): array;
}
