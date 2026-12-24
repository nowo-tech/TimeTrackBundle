<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ScopeVisibility;

use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Since 2.16.0: the host's scope visibility (the only implementation, so the application's autodiscovery aliases the
 * interface to it): `chat:support` for support agents only, `$hidden` for nobody; `$fail` makes it throw; `$flip`
 * shows `chat:support` on every second call (an answer that changes between calls, audit ZPK-v-1).
 */
#[Autoconfigure(public: true)]
final class HookScopeVisibility implements ClientScopeVisibilityInterface
{
    /** @var list<string> */
    public array $supportAgents = [];

    /** @var list<string> Hidden from everybody. */
    public array $hidden = [];

    public bool $fail = false;

    public bool $flip = false;

    public int $calls = 0;

    public function visibleScopes(string $userId, array $requestedScopes): array
    {
        if ($this->fail) {
            throw new RuntimeException('directory down');
        }

        $agent = $this->flip ? ++$this->calls % 2 === 0 : in_array($userId, $this->supportAgents, true);

        return array_values(array_filter($requestedScopes, fn (string $scope): bool => !in_array($scope, $this->hidden, true) && ($scope !== 'chat:support' || $agent)));
    }
}
