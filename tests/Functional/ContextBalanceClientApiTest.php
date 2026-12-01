<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedWorkingCalendar;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Since 2.8.0 (audit ZGZ-L2): without a host balance source, `GET balance` uses the scope of the request's context (as
 * `features.balance` does) when the host maps contexts to scopes.
 */
final class ContextBalanceClientApiTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return [
            'timesheets'   => ['enabled' => true, 'scope_provider' => PeriodScopePolicy::class, 'approver_provider' => StubTimesheetApproverProvider::class],
            'working_time' => ['enabled' => true, 'calendar_provider' => FixedWorkingCalendar::class],
            'client_api'   => ['context' => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context']],
        ];
    }

    public function testTheBundlesBalanceFollowsTheRequestContext(): void
    {
        $policy = self::getContainer()->get(PeriodScopePolicy::class);
        self::assertInstanceOf(PeriodScopePolicy::class, $policy);
        $policy->memberships = [(string) $this->user->getId() => ['org-a', 'personal']];
        $policy->scopes      = [];
        $policy->contexts    = ['org:acme' => 'org-a', 'personal' => 'personal'];
        $policy->failing     = [];
        $user                = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(UserInterface::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::BalanceRead])['token'];

        $org = $this->api('GET', '/api/time-track/balance', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'org:acme']);
        self::assertResponseIsSuccessful();
        self::assertSame('org-a', $org['scope']['key'] ?? null);
        // No header: the default context (personal, which has no working calendar here), never the user's first scope.
        $this->api('GET', '/api/time-track/balance', null, $token);
        self::assertResponseStatusCodeSame(404);
        $me = $this->api('GET', '/api/time-track/me', null, $token);
        self::assertFalse($me['features']['balance'] ?? true, 'features.balance agrees');
        $this->api('GET', '/api/time-track/balance?scope=org-a', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'personal']);
        self::assertResponseStatusCodeSame(404, 'another context\'s scope');
        $me = $this->api('GET', '/api/time-track/me', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'org:acme']);
        self::assertTrue($me['features']['balance'] ?? false);
    }
}
