<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

/**
 * Since 2.16.0: the default {@see ClientScopeVisibilityInterface}: every requested scope is visible (the behaviour up to
 * 2.15).
 */
final class AllowAllClientScopeVisibility implements ClientScopeVisibilityInterface
{
    /**
     * The requested scopes, unchanged.
     */
    public function visibleScopes(string $userId, array $requestedScopes): array
    {
        return $requestedScopes;
    }
}
