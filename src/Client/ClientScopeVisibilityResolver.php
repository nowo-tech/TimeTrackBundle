<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Since 2.16.0: asks the host's {@see ClientScopeVisibilityInterface} for every path that issues scopes (device
 * approval, device token exchange, `POST login`), with the same fail-closed rule everywhere. Not a service of its own:
 * each caller builds one from the port it was given. Stateless (FrankenPHP worker mode).
 */
final readonly class ClientScopeVisibilityResolver
{
    /**
     * @param ClientScopeVisibilityInterface|null $visibility The host port (null or {@see AllowAllClientScopeVisibility} = every scope, not asked)
     */
    public function __construct(
        private ?ClientScopeVisibilityInterface $visibility = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The scopes of one family the person may hold, in the order given; never a scope not given. Fail closed: a
     * failing host check, or a user without an id, hides every scope (the failure is logged without the person).
     *
     * @param list<string> $scopes Scope values of `$family`
     *
     * @return list<string>
     */
    public function visibleScopes(object $user, string $family, array $scopes): array
    {
        $visibility = $this->visibility;
        if (!$visibility instanceof ClientScopeVisibilityInterface || $visibility instanceof AllowAllClientScopeVisibility || $scopes === []) {
            return $scopes;
        }
        $userId = TimeTrackUserRefs::fromUser($user)->id;
        if ($userId === null) {
            return [];
        }
        try {
            $answer = $visibility->visibleScopes($userId, $scopes);
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack hid the requested scopes: the scope visibility check failed.', [
                'bundle'    => 'time_track',
                'action'    => 'scope_visibility_failed',
                'family'    => $family,
                'exception' => $exception::class,
            ]);

            return [];
        }

        return array_values(array_filter($scopes, static fn (string $scope): bool => in_array($scope, $answer, true)));
    }
}
