<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientContextResolver;
use Nowo\TimeTrackBundle\Client\ClientFamilyAuthentication;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Tests\Stub\ReasonedClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientNotificationCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Since 2.4.0 (Beacon spec 262 block B): the modules a person may use, from the host provider over the registered
 * families; fail closed, nothing kept between calls.
 */
final class ClientCapabilitiesResolverTest extends TestCase
{
    public function testWithoutAProviderNothingIsEnforced(): void
    {
        $resolver = new ClientCapabilitiesResolver();

        self::assertFalse($resolver->isEnforced());
        self::assertTrue($resolver->canUse(new TestUser('1', 'a'), 'chat', null));
        self::assertTrue($resolver->isRegistered('time'));
        self::assertFalse($resolver->isRegistered('chat'));
        self::assertSame([
            'context'         => null,
            'modules'         => ['time' => true, 'chat' => false, 'tasks' => false],
            'grantableScopes' => ['time' => DeviceScopeFamilyRegistry::timeFamily()->scopeValues()],
        ], $resolver->capabilitiesOf(new TestUser('1', 'a'), 'time', null));
        self::assertTrue($resolver->canGrant(new TestUser('1', 'a'), 'chat'));
        self::assertTrue($resolver->canUseInRequest(new TestUser('1', 'a'), 'chat', null));
    }

    public function testTheProviderDecidesPerFamilyAndContext(): void
    {
        $provider                  = new StubClientCapabilitiesProvider();
        $provider->allowed         = ['chat', 'voice'];
        $provider->deniedInContext = 'org:x';
        $resolver                  = new ClientCapabilitiesResolver($provider, $this->families());

        self::assertTrue($resolver->isEnforced());
        self::assertSame([
            'context'         => 'personal',
            'modules'         => ['time' => false, 'chat' => true, 'tasks' => false, 'voice' => true],
            'grantableScopes' => ['chat' => ['chat:read'], 'voice' => ['voice:call']],
        ], $resolver->capabilitiesOf(new TestUser('1', 'a'), 'chat', 'personal'));
        self::assertFalse($resolver->canUse(new TestUser('1', 'a'), 'chat', 'org:x'));
        self::assertSame(['a', 'chat', 'org:x'], $provider->asked[3]);
    }

    /** Since 2.9.0: without a provider that says why, every refusal is not_allowed; one that says so gives feature_off. */
    public function testTheRefusalReason(): void
    {
        $user = new TestUser('1', 'a');
        self::assertSame('not_allowed', (new ClientCapabilitiesResolver(new StubClientCapabilitiesProvider(), $this->families()))->refusalReason($user, 'chat'));
        self::assertSame('not_allowed', (new ClientCapabilitiesResolver(null, $this->families()))->refusalReason($user, 'chat'));

        $reasoned             = new ReasonedClientCapabilitiesProvider();
        $reasoned->featureOff = ['chat'];
        self::assertSame('feature_off', (new ClientCapabilitiesResolver($reasoned, $this->families()))->refusalReason($user, 'chat'));
    }

    /** Audit ZDB-L1: grant time asks ANY_CONTEXT; a request without a header asks the policy's default context. */
    public function testGrantAndRequestContextsAreDistinct(): void
    {
        $provider = new StubClientCapabilitiesProvider();
        $policy   = new StubClientContextPolicy();
        $resolver = new ClientCapabilitiesResolver($provider, new DeviceScopeFamilyRegistry(), null, new ClientContextResolver($policy));
        $user     = new TestUser('1', 'person@example.com');

        self::assertTrue($resolver->canGrant($user, 'time'));
        self::assertSame(['person@example.com', 'time', ClientCapabilitiesProviderInterface::ANY_CONTEXT], $provider->asked[0]);
        self::assertSame('personal', $resolver->effectiveContext($user, 'time', null));
        self::assertSame('org:acme', $resolver->effectiveContext($user, 'time', 'org:acme'));

        $provider->deniedInContext = 'personal';
        self::assertFalse($resolver->canUseInRequest($user, 'time', null));
        self::assertTrue($resolver->canUseInRequest($user, 'time', 'org:acme'));
        self::assertTrue($resolver->canGrant($user, 'time'));

        // The policy lists nothing: no default context, refused without asking the provider.
        $policy->fail    = true;
        $provider->asked = [];
        self::assertNull($resolver->effectiveContext($user, 'time', null));
        self::assertFalse($resolver->canUseInRequest($user, 'time', null));
        self::assertSame([], $provider->asked);

        // Without a context policy a request asks with null.
        $plain = new ClientCapabilitiesResolver($provider);
        self::assertTrue($plain->canUseInRequest($user, 'time', null));
        self::assertSame([['person@example.com', 'time', null]], $provider->asked);
    }

    /** Audit ZDB-v-2: the named context is checked for each family, as that family's own requests check it. */
    public function testTheNamedContextIsCheckedPerFamily(): void
    {
        $policy                     = new StubClientContextPolicy();
        $policy->personalOnlyFamily = 'chat';
        $resolver                   = new ClientCapabilitiesResolver(new StubClientCapabilitiesProvider(), $this->families(), null, new ClientContextResolver($policy));
        $user                       = new TestUser('1', 'person@example.com');

        self::assertSame(['time' => true, 'chat' => false, 'tasks' => false, 'voice' => false], $resolver->capabilitiesOf($user, 'time', 'org:acme')['modules']);
        self::assertSame(['time' => true, 'chat' => true, 'tasks' => false, 'voice' => false], $resolver->capabilitiesOf($user, 'time', 'personal')['modules']);
    }

    public function testAFailingProviderRefusesAndLogs(): void
    {
        $provider       = new StubClientCapabilitiesProvider();
        $provider->fail = true;
        $logger         = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $resolver = new ClientCapabilitiesResolver($provider, new DeviceScopeFamilyRegistry(), $logger);

        self::assertFalse($resolver->canUse(new TestUser('1', 'a'), 'time', null));
        self::assertSame(['TimeTrack client capabilities provider failed.'], $logger->messages);
    }

    public function testOnlyTrueGrants(): void
    {
        $provider = new class implements ClientCapabilitiesProviderInterface {
            public function canUse(TimeTrackUserRef $user, string $scopeFamily, ?string $context): bool
            {
                return $scopeFamily === 'time';
            }
        };
        $resolver = new ClientCapabilitiesResolver($provider);

        self::assertTrue($resolver->canUse(new TestUser('1', 'a'), 'time', null));
        self::assertFalse($resolver->canUse(new TestUser('1', 'a'), 'chat', null));
    }

    public function testTheFamilyAuthenticationBodyNamesTheModule(): void
    {
        self::assertSame(['module' => 'chat'], ClientFamilyAuthentication::refused('module_forbidden', 0, 'chat')->body());
        self::assertSame(403, ClientFamilyAuthentication::refused('module_forbidden', 0, 'chat')->status());
        self::assertSame([], ClientFamilyAuthentication::refused('invalid_token')->body());
    }

    /**
     * Since 2.5.1 (Beacon spec 267 C-1): no provider = no `notifications`; keys only for the usable modules; null = text.
     */
    public function testNotificationFieldsComeFromTheProviderForUsableModulesOnly(): void
    {
        $user = new TestUser('1', 'a');
        self::assertNull((new ClientCapabilitiesResolver())->notificationsOf($user, null, ['time' => true, 'chat' => true, 'tasks' => true]));

        $notifications = new StubClientNotificationCapabilitiesProvider();
        $resolver      = new ClientCapabilitiesResolver(notifications: $notifications);
        self::assertSame(['chatPreviewMax' => 'sender', 'tasksPreviewMax' => 'text'], $resolver->notificationsOf($user, 'org:acme', ['time' => true, 'chat' => true, 'tasks' => true]));
        self::assertSame(['tasksPreviewMax' => 'text'], $resolver->notificationsOf($user, null, ['time' => true, 'chat' => false, 'tasks' => true]));
        self::assertSame([['a', 'org:acme', ['chat', 'tasks']], ['a', null, ['tasks']]], $notifications->asked);

        // Nothing usable: an empty object, the provider is not asked.
        self::assertSame([], $resolver->notificationsOf($user, null, ['time' => true, 'chat' => false]));
        self::assertCount(2, $notifications->asked);
    }

    /**
     * Fail closed: a missing module, an unknown value or an exception (logged) is `none`.
     */
    public function testAMissingOrUnknownAnswerOrAFailureIsNone(): void
    {
        $user          = new TestUser('1', 'a');
        $notifications = new StubClientNotificationCapabilitiesProvider();
        $logger        = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $resolver = new ClientCapabilitiesResolver(logger: $logger, notifications: $notifications);
        $modules  = ['chat' => true, 'tasks' => true];

        $notifications->answer = ['chat' => 'TEXT'];
        self::assertSame(['chatPreviewMax' => 'none', 'tasksPreviewMax' => 'none'], $resolver->notificationsOf($user, null, $modules));
        $notifications->answer = ['chat' => 'text', 'tasks' => 'none'];
        self::assertSame(['chatPreviewMax' => 'text', 'tasksPreviewMax' => 'none'], $resolver->notificationsOf($user, null, $modules));
        self::assertSame([], $logger->messages);

        $notifications->fail = true;
        self::assertSame(['chatPreviewMax' => 'none', 'tasksPreviewMax' => 'none'], $resolver->notificationsOf($user, null, $modules));
        self::assertSame(['TimeTrack client notification capabilities provider failed.'], $logger->messages);
    }

    private function families(): DeviceScopeFamilyRegistry
    {
        return new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider([
            'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']],
            'voice' => ['label' => 'Voice', 'scopes' => ['voice:call' => 'Call']],
        ])]);
    }
}
