<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

/**
 * Since 2.18.0: the default {@see ClientEffectiveScopesInterface}: every approved scope stays effective (the behaviour up
 * to 2.17).
 */
final class AllowAllClientEffectiveScopes implements ClientEffectiveScopesInterface
{
    /**
     * The approved scopes, unchanged.
     */
    public function effectiveScopes(string $userId, string $clientType, array $approvedScopes): array
    {
        return $approvedScopes;
    }
}
