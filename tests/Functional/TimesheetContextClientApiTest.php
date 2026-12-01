<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientBalanceSource;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\Timesheet\Period;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Symfony\Component\Security\Core\User\UserInterface;

use function end;

/**
 * Since 2.8.0: the client API of timesheets in the request's context (TT-3, `X-Beacon-Context`), the scope's own period
 * kind (TT-1), the withdraw reason (TT-2) and the host balance source (TT-4).
 */
final class TimesheetContextClientApiTest extends FunctionalTestCase
{
    private const ORG = ['HTTP_X_BEACON_CONTEXT' => 'org:acme'];

    private const PERSONAL = ['HTTP_X_BEACON_CONTEXT' => 'personal'];

    private PeriodScopePolicy $policy;

    private StubClientBalanceSource $balance;

    protected static function timeTrackConfig(): array
    {
        return [
            'timesheets' => ['enabled' => true, 'scope_provider' => PeriodScopePolicy::class, 'approver_provider' => StubTimesheetApproverProvider::class, 'withdraw_reason' => 'required'],
            'client_api' => [
                'context'          => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'balance_provider' => StubClientBalanceSource::class,
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $policy = self::getContainer()->get(PeriodScopePolicy::class);
        self::assertInstanceOf(PeriodScopePolicy::class, $policy);
        $this->policy              = $policy;
        $this->policy->memberships = [(string) $this->user->getId() => ['personal', 'org-acme']];
        $this->policy->scopes      = ['org-acme' => new TimesheetScope('org-acme', 'Acme', null, ['2020-01-06' => TimesheetPeriodKind::Week, TimesheetScope::nextChangeDate('2021-01-01') => TimesheetPeriodKind::Month])];
        $this->policy->contexts    = ['org:acme' => 'org-acme', 'personal' => 'personal'];
        $this->policy->active      = ['org-acme'];
        $this->policy->failing     = [];
        $balance                   = self::getContainer()->get(StubClientBalanceSource::class);
        self::assertInstanceOf(StubClientBalanceSource::class, $balance);
        $this->balance = $balance;
    }

    public function testTimesheetsFollowTheRequestContext(): void
    {
        $token = $this->token();

        $org = $this->api('GET', '/api/time-track/timesheets', null, $token, self::ORG);
        self::assertResponseIsSuccessful();
        self::assertSame(['key' => 'org-acme', 'label' => 'Acme'], $org['scope'] ?? null);
        self::assertSame('month', $org['period']['kind'] ?? null, 'TT-1: the scope\'s own period kind');
        self::assertSame('required', $org['withdrawReason'] ?? null);

        // No header: the user's default context (the policy's first, personal), never the first scope (org-acme).
        $personal = $this->api('GET', '/api/time-track/timesheets', null, $token);
        self::assertSame('personal', $personal['scope']['key'] ?? null);
        self::assertSame('week', $personal['period']['kind'] ?? null);

        $this->api('GET', '/api/time-track/timesheets?scope=org-acme', null, $token, self::PERSONAL);
        self::assertResponseStatusCodeSame(404, 'a scope that is not the context\'s');
        $this->api('GET', '/api/time-track/timesheets?scope=org-acme', null, $token, self::ORG);
        self::assertResponseIsSuccessful();

        $me = $this->api('GET', '/api/time-track/me', null, $token, self::ORG);
        self::assertTrue($me['features']['timesheets'] ?? false);
        self::assertTrue($me['features']['balance'] ?? false, 'TT-4: the host says org:acme has a balance');
        self::assertSame('org-acme', $me['timesheet']['scopeKey'] ?? null);
        self::assertSame('month', $me['timesheet']['periodKind'] ?? null);
        $me = $this->api('GET', '/api/time-track/me', null, $token, self::PERSONAL);
        self::assertSame('personal', $me['timesheet']['scopeKey'] ?? null);
        self::assertFalse($me['features']['balance'] ?? true);

        // A context the host maps to no scope, a scope that is not the user's, and a failing map answer 404.
        $this->policy->contexts = ['org:acme' => 'org-other'];
        $this->api('GET', '/api/time-track/timesheets', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(404);
        $this->policy->contexts = [];
        $this->api('GET', '/api/time-track/timesheets', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(404);
        $me = $this->api('GET', '/api/time-track/me', null, $token, self::ORG);
        self::assertFalse($me['features']['timesheets'] ?? true);
        self::assertIsArray($me);
        self::assertArrayHasKey('timesheet', $me);
        self::assertNull($me['timesheet']);
        $this->policy->failing = ['org:acme'];
        $this->api('GET', '/api/time-track/timesheets', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(404);

        // A context policy without any context for the user: no default context.
        $contexts = self::getContainer()->get(StubClientContextPolicy::class);
        self::assertInstanceOf(StubClientContextPolicy::class, $contexts);
        $contexts->fail        = true;
        $this->policy->failing = [];
        $this->api('GET', '/api/time-track/balance', null, $token);
        self::assertResponseStatusCodeSame(404);
        $this->policy->contexts = ['org:acme' => 'org-acme', 'personal' => 'personal'];
        $this->api('GET', '/api/time-track/timesheets', null, $token);
        self::assertResponseStatusCodeSame(404, 'no context, no timesheet scope');
        $contexts->fail = false;
    }

    /** TT-1: before the first period of the context's scope there is no current timesheet. */
    public function testBeforeTheFirstPeriodTheSummaryIsNull(): void
    {
        $this->policy->scopes = ['org-acme' => new TimesheetScope('org-acme', 'Acme', null, ['2098-01-01' => TimesheetPeriodKind::Month])];
        $me                   = $this->api('GET', '/api/time-track/me', null, $this->token(), self::ORG);
        self::assertIsArray($me);
        self::assertTrue($me['features']['timesheets'] ?? false);
        self::assertArrayHasKey('timesheet', $me);
        self::assertNull($me['timesheet']);
        $this->api('GET', '/api/time-track/timesheets', null, $this->token(), self::ORG);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAWithdrawNeedsAReason(): void
    {
        $token = $this->token();
        $sheet = $this->api('POST', '/api/time-track/timesheets/previous/submit', [], $token, self::ORG);
        self::assertResponseIsSuccessful();
        self::assertSame('submitted', $sheet['status'] ?? null);
        $key = (string) ($sheet['period']['key'] ?? '');
        self::assertSame(TimesheetPeriodKind::Month, Period::fromAnyKey($key)->kind);

        $refused = $this->api('POST', '/api/time-track/timesheets/' . $key . '/withdraw', [], $token, self::ORG);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('reason_required', $refused['error'] ?? null);
        $this->api('POST', '/api/time-track/timesheets/' . $key . '/withdraw', ['reason' => 'short'], $token, self::ORG);
        self::assertResponseStatusCodeSame(422);
        $invalid = $this->api('POST', '/api/time-track/timesheets/' . $key . '/withdraw', ['reason' => 5], $token, self::ORG);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_request', $invalid['error'] ?? null);

        $withdrawn = $this->api('POST', '/api/time-track/timesheets/' . $key . '/withdraw', ['reason' => 'The hours of the 3rd are wrong.'], $token, self::ORG);
        self::assertResponseIsSuccessful();
        self::assertSame('open', $withdrawn['status'] ?? null);
        $events = $withdrawn['events'] ?? [];
        self::assertIsArray($events);
        $last = end($events);
        self::assertSame(['withdrawn', 'The hours of the 3rd are wrong.'], [$last['action'] ?? null, $last['comment'] ?? null]);
        self::assertCount(2, $events);
    }

    public function testTheBalanceIsTheHostsInTheRequestContext(): void
    {
        $token = $this->token();

        $body = $this->api('GET', '/api/time-track/balance?scope=ignored', null, $token, self::ORG);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertArrayHasKey('scope', $body);
        self::assertArrayHasKey('balanceSeconds', $body);
        self::assertNull($body['scope']);
        self::assertSame('org:acme', $body['context'] ?? null);
        self::assertNull($body['balanceSeconds'], 'the host shows no running balance');
        self::assertSame([], $body['overtime'] ?? null);
        self::assertSame('register', $body['source'] ?? null);
        $asked = $this->balance->asked[0];
        self::assertSame([(string) $this->user->getId(), 'org:acme'], [$asked[0], $asked[1]]);
        self::assertSame('1', Period::date($asked[2])->format('N'), 'the default range is the current ISO week');
        self::assertSame(6, Period::date($asked[2])->diff(Period::date($asked[3]))->days);

        foreach (['from=2026-01-01&to=2026-06-01', 'from=2026-02-01&to=2026-01-01', 'from=1999-12-30&to=2000-01-02', 'from=2026-02-30&to=2026-03-01'] as $query) {
            $this->api('GET', '/api/time-track/balance?' . $query, null, $token, self::ORG);
            self::assertResponseStatusCodeSame(400, $query);
        }
        $this->balance->refusedFrom = '2026-03-01';
        $this->api('GET', '/api/time-track/balance?from=2026-03-01&to=2026-03-31', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(400, 'a range the host refuses');
        $this->balance->empty = true;
        $this->api('GET', '/api/time-track/balance?from=2026-04-01&to=2026-04-30', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(404);
        $this->api('GET', '/api/time-track/balance', null, $token, self::PERSONAL);
        self::assertResponseStatusCodeSame(404, 'no balance in that context');
        self::assertCount(3, $this->balance->asked, 'an unavailable context and an invalid range never reach the report');
    }

    /** The preflight of `POST entries` is answered by `GET entries` on the same path (one route per method and path). */
    /** Audit ZGZ-I1: a failing host register never breaks `GET me`; only the exception class is logged. */
    public function testAFailingHostBalanceIsNoBalance(): void
    {
        $token               = $this->token();
        $this->balance->fail = true;
        $me                  = $this->api('GET', '/api/time-track/me', null, $token, self::ORG);
        self::assertResponseIsSuccessful();
        self::assertFalse($me['features']['balance'] ?? true);
        $this->api('GET', '/api/time-track/balance', null, $token, self::ORG);
        self::assertResponseStatusCodeSame(404);
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertContains('TimeTrack host balance source failed.', $logger->messages());
        self::assertNotContains('register down for org:acme', $logger->contextValues());
        $this->balance->fail = false;
    }

    public function testThePreflightOfCreateEntriesIsAnswered(): void
    {
        $this->api('OPTIONS', '/api/time-track/v1/entries', null, null, ['HTTP_ORIGIN' => 'chrome-extension://functional', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        self::assertResponseStatusCodeSame(204);
    }

    private function token(): string
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(UserInterface::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);

        return (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::TimesheetRead, ClientScope::TimesheetWrite, ClientScope::BalanceRead])['token'];
    }
}
