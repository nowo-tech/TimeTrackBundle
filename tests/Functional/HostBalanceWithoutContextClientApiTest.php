<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientBalanceSource;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Since 2.8.0 (TT-4): a host balance source without a client context policy answers in the single context `''`, and the
 * bundle's working-time balance stays off.
 */
final class HostBalanceWithoutContextClientApiTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['client_api' => ['balance_provider' => StubClientBalanceSource::class]];
    }

    public function testTheBalanceComesFromTheHost(): void
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(UserInterface::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::BalanceRead])['token'];

        $body = $this->api('GET', '/api/time-track/balance?from=2026-11-02&to=2026-11-08', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame('', $body['context'] ?? null);
        self::assertSame('register', $body['source'] ?? null);
        $me = $this->api('GET', '/api/time-track/me', null, $token);
        self::assertTrue($me['features']['balance'] ?? false);
        self::assertFalse($me['features']['timesheets'] ?? true);
    }
}
