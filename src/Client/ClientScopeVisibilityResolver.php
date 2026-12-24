<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Doctrine\DBAL\Exception as DBALException;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TransactionContract\TransientStorageFailure;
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
     * Since audit ZPK-1 a database failure (`Doctrine\DBAL\Exception`, `TransientStorageFailure`) is rethrown instead,
     * so the caller's transaction rolls back (or is replayed) rather than going on after a failed statement.
     *
     * @param list<string> $scopes Scope values of `$family`
     *
     * @throws DBALException|TransientStorageFailure When the hook's own database access failed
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
        } catch (DBALException|TransientStorageFailure $failure) {
            // Since 2.16.0 (audit ZPK-1): a database failure is not "hidden": the ask may run inside the bundle's locked
            // unit on the shared connection, so it reaches the transaction runner (rollback, transient replay).
            throw $failure;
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
