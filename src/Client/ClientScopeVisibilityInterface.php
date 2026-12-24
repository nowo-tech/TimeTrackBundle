<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;

/**
 * Since 2.16.0 (Beacon 2026-12-23): host port that answers which of the scopes a device request asks for the person may
 * hold, e.g. `chat:support` only for support agents. The device approval shows only those scopes (the bundle's page, and
 * {@see DeviceAuthorizationService::approvableFamilies()} for a host's own page), and
 * {@see DeviceAuthorizationService::approve()} asks again under the request's row lock and grants only those: a hidden
 * scope is never granted, whatever the form posts. A family with no visible scope left is refused like a family the
 * person may not use ({@see DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED}).
 *
 * Alias the interface to your service to replace the default {@see AllowAllClientScopeVisibility} (every scope visible,
 * as up to 2.15). Answer from the same permission checks as the web; deny by default for a scope you do not know.
 *
 * The answer is cut down to the requested scopes (anything else is ignored, it never adds a scope). An exception is
 * treated as "every requested scope hidden" (fail closed): nothing of that family is granted and a neutral warning is
 * logged. A database failure (`Doctrine\DBAL\Exception`) is not treated as hidden: it is rethrown, so the bundle's
 * transaction rolls back (audit ZPK-1).
 *
 * Must be read-only and cheap: no writes and no locking reads (`SELECT … FOR UPDATE` / `FOR SHARE`), since it may run
 * inside the bundle's locked unit on the shared connection. Keep no request, user or tenant data in the service between
 * calls (FrankenPHP worker mode, kernel reset false).
 */
interface ClientScopeVisibilityInterface
{
    /**
     * The requested scopes the person may hold.
     *
     * @param string $userId The person's id (the string form of `getId()`, as in the bundle's `user_id` columns)
     * @param list<string> $requestedScopes Scope values of one family, as the device asked for them
     *
     * @return list<string> The visible scopes (a subset of `$requestedScopes`; other values are ignored)
     */
    public function visibleScopes(string $userId, array $requestedScopes): array;
}
