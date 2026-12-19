<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function hash;

/**
 * Since 2.12.0: desktop update credentials without the device token exchange (no device cascade): a sign-out still
 * keeps the credential, and revoking the device's time session by its id ends it through the token revoker.
 */
final class DesktopUpdateCredentialWithoutExchangeTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['client_api' => ['update_credential' => ['enabled' => true]]];
    }

    public function testSignOutKeepsItAndRevokingTheSessionEndsIt(): void
    {
        [$session, $update] = $this->signIn();
        $this->api('POST', '/api/time-track/v1/logout', null, $session);
        self::assertResponseStatusCodeSame(204);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update));

        [$session, $update] = $this->signIn();
        $sessionId          = (string) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM time_track_client_tokens WHERE token_hash = ?', [hash('sha256', $session)]);
        $revoker            = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($sessionId, $this->user));

        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = ?', [DesktopUpdateCredentials::FAMILY]), 'the first device keeps its own');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function signIn(): array
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        $update = $body['updateCredential'] ?? null;
        self::assertIsArray($update);
        self::assertIsString($body['token'] ?? null);
        self::assertIsString($update['token'] ?? null);

        return [$body['token'], $update['token']];
    }

    private function updater(string $bearer): ClientUpdaterAccess|Response
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard->authenticateUpdater(Request::create('/updates', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'REMOTE_ADDR' => '203.0.113.9']));
    }
}
