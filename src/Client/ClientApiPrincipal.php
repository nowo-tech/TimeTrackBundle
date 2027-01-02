<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Entity\ClientToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Authenticated caller of a client API request: the token user and the session token. Built by the bundle's API guard
 * for its own controllers; not a host port (since 1.23.0 marked internal, REQ-ARCH-001 rule 3).
 *
 * @internal
 */
final readonly class ClientApiPrincipal
{
    /**
     * Pairs the user with the token.
     *
     * @param string|null $contextKey Since 2.2.0: the tenant context the request named and the host policy allowed (null = none)
     * @param list<string>|null $scopes Since 2.18.0: the effective scopes of this request (null = the token's stored scopes)
     */
    public function __construct(
        public UserInterface $user,
        public ClientToken $token,
        public ?string $contextKey = null,
        public ?array $scopes = null,
    ) {
    }

    /**
     * Since 2.18.0 (Beacon #797): the scope values this request may use — the effective list the guard worked out, else
     * the token's stored scopes.
     *
     * @return list<string>
     */
    public function scopeValues(): array
    {
        return $this->scopes ?? $this->token->getScopeValues();
    }
}
