<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Tests\Support\MonitoringFixtures;

use function gmdate;

/**
 * Since 2.18.1 (Beacon #797 AC-6): with `client_api.identity_scope.enabled`, a desktop token from a sign-in older than
 * monitoring (no `monitoring:write`) keeps `features.monitoring: true` while the host has a policy for the person — the
 * cue for Desktop to offer "Approve again" — but the monitoring routes still refuse it and the body carries no
 * `monitoring` policy. A token with the scope gets both.
 */
final class DesktopIdentityTokenMonitoringTest extends MonitoringTestCase
{
    protected static function timeTrackConfig(): array
    {
        $config                                 = parent::timeTrackConfig();
        $config['client_api']['identity_scope'] = ['enabled' => true];

        return $config;
    }

    public function testAnOldSignInTokenSeesMonitoringButCannotUseIt(): void
    {
        $token = $this->token(null, ClientScope::TimerRead, ClientScope::TimerWrite, ClientScope::TasksRead, ClientScope::EntriesRead);
        $me    = $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseIsSuccessful();
        self::assertIsArray($me);
        self::assertNotContains('monitoring:write', (array) ($me['scopes'] ?? []));
        self::assertTrue($me['features']['monitoring'] ?? null, 'the host has a policy for the person');
        self::assertArrayNotHasKey('monitoring', $me, 'the policy itself needs monitoring:write');

        $body = $this->api('POST', self::ACK, ['policyVersion' => 7, 'noticeSha256' => MonitoringFixtures::noticeSha256(), 'shownAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now())], $token, ['HTTP_IDEMPOTENCY_KEY' => 'ack-1']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $body['error'] ?? null);
        self::assertSame('Bearer error="insufficient_scope", scope="monitoring:write"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testATokenWithTheScopeGetsThePolicy(): void
    {
        $me = $this->api('GET', '/api/time-track/v1/me', null, $this->token());
        self::assertResponseIsSuccessful();
        self::assertTrue($me['features']['monitoring'] ?? null);
        self::assertIsArray($me['monitoring'] ?? null);
    }

    public function testNoPolicyMeansNoFeature(): void
    {
        $this->policySource()->policy = null;
        $me                           = $this->api('GET', '/api/time-track/v1/me', null, $this->token(null, ClientScope::TimerRead));
        self::assertIsArray($me);
        self::assertFalse($me['features']['monitoring'] ?? null);
        self::assertArrayNotHasKey('monitoring', $me);
    }
}
