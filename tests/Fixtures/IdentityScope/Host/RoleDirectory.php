<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host;

use Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

use function array_filter;
use function array_values;
use function in_array;
use function str_starts_with;

/**
 * Since 2.18.0 (Beacon #797): the host's role directory behind both ports, like Beacon's scope visibility. A person in
 * `$viewers` may hold `identity:read` only; anybody else every time scope, and `identity:read` too while
 * `$identityVisible` is true (the instance switch). `$failEffective` makes the per-request check throw; `$dropped` scopes are taken out of every per-request answer. Records the
 * per-request questions (nothing else is kept between calls).
 */
#[Autoconfigure(public: true)]
final class RoleDirectory implements ClientScopeVisibilityInterface, ClientEffectiveScopesInterface
{
    /** @var list<string> user ids */
    public array $viewers = [];

    public bool $identityVisible = true;

    public bool $failEffective = false;

    /** @var list<string> Scopes the per-request check drops for everybody (audit ZWB-1: a narrowing port) */
    public array $dropped = [];

    /** @var list<array{string, string, list<string>}> user id, client type, approved scopes */
    public array $effectiveAsked = [];

    public function visibleScopes(string $userId, array $requestedScopes): array
    {
        return $this->allowed($userId, $requestedScopes);
    }

    public function effectiveScopes(string $userId, string $clientType, array $approvedScopes): array
    {
        $this->effectiveAsked[] = [$userId, $clientType, $approvedScopes];
        if ($this->failEffective) {
            throw new RuntimeException('directory down');
        }

        return array_values(array_filter($this->allowed($userId, $approvedScopes), fn (string $scope): bool => !in_array($scope, $this->dropped, true)));
    }

    public function reset(): void
    {
        $this->viewers         = [];
        $this->identityVisible = true;
        $this->failEffective   = false;
        $this->dropped         = [];
        $this->effectiveAsked  = [];
    }

    /**
     * @param list<string> $scopes
     *
     * @return list<string>
     */
    private function allowed(string $userId, array $scopes): array
    {
        $viewer = in_array($userId, $this->viewers, true);

        return array_values(array_filter($scopes, fn (string $scope): bool => $scope === 'identity:read' ? $this->identityVisible : (!$viewer || str_starts_with($scope, 'chat:'))));
    }
}
