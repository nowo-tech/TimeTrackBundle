<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface;
use RuntimeException;

use function array_filter;
use function array_values;
use function in_array;

/**
 * The effective scopes port of IdentityScopePolicyTest (Since 2.18.0): the approved scopes in `$allowed` (null: it throws).
 */
final class RecordingEffectiveScopes implements ClientEffectiveScopesInterface
{
    /** @var list<array{string, string, list<string>}> */
    public array $asked = [];

    /**
     * @param list<string>|null $allowed
     */
    public function __construct(private readonly ?array $allowed)
    {
    }

    public function effectiveScopes(string $userId, string $clientType, array $approvedScopes): array
    {
        $this->asked[] = [$userId, $clientType, $approvedScopes];
        if ($this->allowed === null) {
            throw new RuntimeException('down');
        }

        return array_values(array_filter($approvedScopes, fn (string $scope): bool => in_array($scope, $this->allowed, true)));
    }
}
