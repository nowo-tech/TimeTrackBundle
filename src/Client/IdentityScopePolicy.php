<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Since 2.18.0 (Beacon #797, desktop identity token contract §3, §6, §9.1): the rules of the `identity:read` scope and of
 * the effective scopes of a `time` token, in one place. Off unless `client_api.identity_scope.enabled` is true; off, it
 * never grants, accepts or lists `identity:read`, and a token's effective scopes are its stored ones (the 2.17 answer).
 *
 * On:
 *
 * - `identity:read` is granted to a `desktop` client only, when the host's {@see ClientScopeVisibilityInterface} lets
 *   the person hold it; never by a password login ({@see ClientScope::grantableByPassword()}), never as a default.
 * - A `time` grant keeps its time-data scopes when the person may track time and holds at least one; otherwise it is
 *   `["identity:read"]` alone (or nothing). `identity:read` is never listed next to a time-data scope (it is implied).
 * - The effective scopes of a request are *approved ∩ allowed now* ({@see ClientEffectiveScopesInterface}); with no
 *   time-data scope left a `desktop` token gets `["identity:read"]`, never an empty list.
 *
 * Stateless: every answer is asked per call (FrankenPHP worker mode, kernel reset false).
 *
 * @internal
 */
final readonly class IdentityScopePolicy
{
    /** The scope value. */
    public const SCOPE = 'identity:read';

    private ClientScopeVisibilityResolver $visibility;

    private LoggerInterface $logger;

    /**
     * @param bool $enabled `client_api.identity_scope.enabled`
     * @param ClientScopeVisibilityInterface|null $visibility Whether the person may hold `identity:read` (null = every scope visible)
     * @param ClientEffectiveScopesInterface|null $effectiveScopes The scopes the person may still hold on each request (null = every approved scope)
     */
    public function __construct(
        private bool $enabled = false,
        ?ClientScopeVisibilityInterface $visibility = null,
        private ?ClientEffectiveScopesInterface $effectiveScopes = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger     = $logger ?? new NullLogger();
        $this->visibility = new ClientScopeVisibilityResolver($visibility, $this->logger);
    }

    /**
     * Whether `client_api.identity_scope.enabled` is true.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Whether a client of this type may hold `identity:read` (on, `desktop` only).
     */
    public function allowsClient(?ClientType $clientType): bool
    {
        return $this->enabled && $clientType === ClientType::Desktop;
    }

    /**
     * Whether `identity:read` may be granted to the person for this client now: on, a `desktop` client, and the host's
     * scope visibility lets the person hold it (fail closed: a failing check hides it).
     */
    public function isGrantable(object $user, ?ClientType $clientType): bool
    {
        return $this->allowsClient($clientType) && $this->visibility->visibleScopes($user, DeviceScopeFamily::TIME, [self::SCOPE]) === [self::SCOPE];
    }

    /**
     * The scopes a `time` grant (device approval, token fetch) gets from the visible scopes of the request.
     *
     * @param list<string> $visible The visible scopes of the request, in its order
     * @param bool $tracksTime Whether the person may use time tracking ({@see ClientCapabilitiesResolver::canGrant()})
     *
     * @return list<string> The time-data scopes, `["identity:read"]` alone, or an empty list (nothing to grant)
     */
    public function grantScopes(object $user, ?ClientType $clientType, array $visible, bool $tracksTime): array
    {
        $data = array_values(array_filter($visible, ClientScope::isDataValue(...)));
        if ($tracksTime && $data !== []) {
            return $data;
        }

        return $this->isGrantable($user, $clientType) ? [self::SCOPE] : [];
    }

    /**
     * The effective scopes of a request made with this token (its stored scopes for another family, or while off).
     *
     * @return list<string>
     */
    public function effectiveScopes(ClientToken $token, object $user): array
    {
        $approved = $token->getScopeValues();
        if (!$this->enabled || !$token->isTimeFamily()) {
            return $approved;
        }
        $allowed = $approved;
        $port    = $this->effectiveScopes;
        if ($port instanceof ClientEffectiveScopesInterface && !$port instanceof AllowAllClientEffectiveScopes) {
            $userId = TimeTrackUserRefs::fromUser($user)->id;
            try {
                $answer = $userId === null ? [] : $port->effectiveScopes($userId, $token->getClientType()->value, $approved);
            } catch (Throwable $exception) {
                // Fail closed: no time-data scope; REQ-OBS-001: the exception class only, never the person.
                $this->logger->warning('TimeTrack effective scopes check failed; the token keeps no time-data scope for this request.', ['bundle' => 'time_track', 'action' => 'effective_scopes_failed', 'exception' => $exception::class]);
                $answer = [];
            }
            $allowed = array_values(array_filter($approved, static fn (string $scope): bool => in_array($scope, $answer, true)));
        }
        if (ClientScope::holdsDataValue($allowed)) {
            return array_values(array_filter($allowed, ClientScope::isDataValue(...)));
        }

        // Audit ZWB-6: a token issued with no scope (a password login before 2.18.0) never becomes an identity token.
        return $approved !== [] && $this->allowsClient($token->getClientType()) ? [self::SCOPE] : [];
    }

    /**
     * Whether an effective scope list is the identity list alone (the identity routes skip the module check for it).
     *
     * @param list<string> $scopes
     */
    public function isIdentityOnly(array $scopes): bool
    {
        return $this->enabled && $scopes === [self::SCOPE];
    }
}
