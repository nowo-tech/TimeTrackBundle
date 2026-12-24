<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use RuntimeException;

use function array_values;
use function in_array;

/**
 * Since 2.16.0: hides the listed scopes (or fails), and records what it was asked.
 */
final class StubClientScopeVisibility implements ClientScopeVisibilityInterface
{
    /** @var list<string> */
    public array $hidden = [];

    /** @var list<string> Returned too, though never requested (the bundle must ignore them). */
    public array $extra = [];

    public bool $fail = false;

    /** @var list<array{0: string, 1: list<string>}> */
    public array $calls = [];

    public function visibleScopes(string $userId, array $requestedScopes): array
    {
        $this->calls[] = [$userId, $requestedScopes];
        if ($this->fail) {
            throw new RuntimeException('directory down for u-1');
        }
        $visible = [];
        foreach ($requestedScopes as $scope) {
            if (!in_array($scope, $this->hidden, true)) {
                $visible[] = $scope;
            }
        }

        return array_values([...$visible, ...$this->extra]);
    }
}
