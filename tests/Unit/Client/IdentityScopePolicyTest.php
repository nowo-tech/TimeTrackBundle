<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\AllowAllClientEffectiveScopes;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\IdentityScopePolicy;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingEffectiveScopes;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Since 2.18.0 (Beacon #797): the rules of `identity:read` and of the effective scopes, off by default, fail closed.
 */
final class IdentityScopePolicyTest extends TestCase
{
    private const DATA = ['timer:read', 'timer:write', 'tasks:read', 'entries:read'];

    public function testOffByDefault(): void
    {
        $policy = new IdentityScopePolicy();
        $user   = new TestUser('7', 'ana@example.com');

        self::assertFalse($policy->isEnabled());
        self::assertFalse($policy->allowsClient(ClientType::Desktop));
        self::assertFalse($policy->isGrantable($user, ClientType::Desktop));
        self::assertSame([], $policy->grantScopes($user, ClientType::Desktop, [], false), 'no identity grant while off');
        self::assertSame(['timer:read'], $policy->grantScopes($user, ClientType::Desktop, ['identity:read', 'timer:read'], true));
        self::assertFalse($policy->isIdentityOnly(['identity:read']));
        // The stored scopes, never the port's answer.
        $port   = $this->port([]);
        $policy = new IdentityScopePolicy(false, null, $port);
        self::assertSame(self::DATA, $policy->effectiveScopes($this->token(self::DATA), $user));
        self::assertSame([], $port->asked);
    }

    public function testTheIdentityScopeIsForDesktopsTheHostLetsHoldIt(): void
    {
        $user   = new TestUser('7', 'ana@example.com');
        $policy = new IdentityScopePolicy(true);
        self::assertTrue($policy->isEnabled());
        self::assertTrue($policy->allowsClient(ClientType::Desktop));
        self::assertFalse($policy->allowsClient(ClientType::Extension));
        self::assertFalse($policy->allowsClient(null));
        self::assertTrue($policy->isGrantable($user, ClientType::Desktop));
        self::assertFalse($policy->isGrantable($user, ClientType::Extension));
        self::assertFalse($policy->isGrantable($user, null), 'an unknown client gets no identity scope');

        $hidden = new IdentityScopePolicy(true, $this->visibility([]));
        self::assertFalse($hidden->isGrantable($user, ClientType::Desktop));
        $failing = new IdentityScopePolicy(true, $this->visibility(null));
        self::assertFalse($failing->isGrantable($user, ClientType::Desktop), 'a failing check hides it');
        self::assertFalse((new IdentityScopePolicy(true, $this->visibility(['identity:read'])))->isGrantable(new stdClass(), ClientType::Desktop), 'a person without an id');
    }

    public function testAGrantIsItsDataScopesOrTheIdentityScopeAlone(): void
    {
        $user   = new TestUser('7', 'ana@example.com');
        $policy = new IdentityScopePolicy(true);

        self::assertSame(self::DATA, $policy->grantScopes($user, ClientType::Desktop, self::DATA, true), 'a member: unchanged');
        self::assertSame(['timer:read'], $policy->grantScopes($user, ClientType::Desktop, ['identity:read', 'timer:read'], true), 'implied, never listed next to data');
        self::assertSame(['identity:read'], $policy->grantScopes($user, ClientType::Desktop, [], true), 'a member with no visible data scope');
        self::assertSame(['identity:read'], $policy->grantScopes($user, ClientType::Desktop, self::DATA, false), 'a viewer never gets data scopes');
        self::assertSame([], $policy->grantScopes($user, ClientType::Extension, [], false));
        self::assertSame(['timer:read'], $policy->grantScopes($user, ClientType::Extension, ['identity:read', 'timer:read'], true));
        self::assertSame([], $policy->grantScopes($user, ClientType::Extension, ['identity:read'], true));
    }

    public function testEffectiveScopesAreApprovedIntersectAllowedAndNeverEmptyForADesktop(): void
    {
        $user = new TestUser('7', 'ana@example.com');

        $port   = $this->port(['timer:read', 'chat:read']);
        $policy = new IdentityScopePolicy(true, null, $port);
        self::assertSame(['timer:read'], $policy->effectiveScopes($this->token(self::DATA), $user), 'never wider than approved');
        self::assertSame([['7', 'desktop', self::DATA]], $port->asked);

        $none = new IdentityScopePolicy(true, null, $this->port([]));
        self::assertSame(['identity:read'], $none->effectiveScopes($this->token(self::DATA), $user), 'a member who lost time tracking');
        self::assertSame(['identity:read'], $none->effectiveScopes($this->token(['identity:read']), $user));
        self::assertSame([], $none->effectiveScopes($this->token(self::DATA, ClientType::Extension), $user), 'an extension is never identity-only');
        self::assertSame([], $none->effectiveScopes($this->token([]), $user), 'audit ZWB-6: a token issued with no scope never becomes an identity token');
        self::assertTrue($none->isIdentityOnly(['identity:read']));
        self::assertFalse($none->isIdentityOnly(['identity:read', 'timer:read']));

        // A viewer who became a member keeps identity only: the port cannot add a scope.
        $all = new IdentityScopePolicy(true, null, $this->port(self::DATA));
        self::assertSame(['identity:read'], $all->effectiveScopes($this->token(['identity:read']), $user));
        // A stored list with both keeps the data scopes only.
        self::assertSame(['timer:read'], $all->effectiveScopes($this->token(['identity:read', 'timer:read']), $user));

        // The default port (and none) keeps every approved scope without being asked.
        self::assertSame(self::DATA, (new IdentityScopePolicy(true, null, new AllowAllClientEffectiveScopes()))->effectiveScopes($this->token(self::DATA), $user));
        self::assertSame(self::DATA, (new IdentityScopePolicy(true))->effectiveScopes($this->token(self::DATA), $user));
        self::assertSame(self::DATA, (new AllowAllClientEffectiveScopes())->effectiveScopes('7', 'desktop', self::DATA));

        // Another family: its stored scopes, never asked.
        $family = new ClientToken('hash-chat', new DateTimeImmutable('+1 hour'), $user, ClientType::Desktop, null, null, ['chat:read'], 'chat');
        $port   = $this->port([]);
        self::assertSame(['chat:read'], (new IdentityScopePolicy(true, null, $port))->effectiveScopes($family, $user));
        self::assertSame([], $port->asked);
    }

    public function testAFailingPortOrAPersonWithoutAnIdFailsClosed(): void
    {
        $logger = new RecordingLogger();
        $policy = new IdentityScopePolicy(true, null, $this->port(null), $logger);
        self::assertSame(['identity:read'], $policy->effectiveScopes($this->token(self::DATA), new TestUser('7', 'ana@example.com')));
        self::assertSame(['bundle' => 'time_track', 'action' => 'effective_scopes_failed', 'exception' => RuntimeException::class], $logger->records[0]['context'] ?? null);

        $port = $this->port(self::DATA);
        self::assertSame(['identity:read'], (new IdentityScopePolicy(true, null, $port))->effectiveScopes($this->token(self::DATA, ClientType::Desktop, new stdClass()), new stdClass()));
        self::assertSame([], $port->asked, 'not asked without an id');
    }

    /**
     * @param list<string> $scopes
     */
    private function token(array $scopes, ClientType $clientType = ClientType::Desktop, ?object $user = null): ClientToken
    {
        return new ClientToken('hash', new DateTimeImmutable('+1 hour'), $user ?? new TestUser('7', 'ana@example.com'), $clientType, null, null, $scopes);
    }

    /**
     * @param list<string>|null $allowed Null = throws
     */
    private function port(?array $allowed): RecordingEffectiveScopes
    {
        return new RecordingEffectiveScopes($allowed);
    }

    /**
     * @param list<string>|null $visible Null = throws
     */
    private function visibility(?array $visible): ClientScopeVisibilityInterface
    {
        return new class($visible) implements ClientScopeVisibilityInterface {
            /**
             * @param list<string>|null $visible
             */
            public function __construct(private readonly ?array $visible)
            {
            }

            /**
             * The requested scopes that are visible.
             */
            public function visibleScopes(string $userId, array $requestedScopes): array
            {
                if ($this->visible === null) {
                    throw new RuntimeException('down');
                }

                return array_values(array_filter($requestedScopes, fn (string $scope): bool => in_array($scope, $this->visible, true)));
            }
        };
    }
}
