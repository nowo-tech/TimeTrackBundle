<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Since 2.12.0: with `client_api.update_credential` off (the default) no update credential is issued, the revoke route
 * answers 404, an update-credential-shaped Bearer value is 401 on the updater route too, and a session token opens it
 * as `authenticateAnyFamily()` does.
 */
final class DesktopUpdateCredentialOffTest extends FunctionalTestCase
{
    public function testNothingIsIssuedOrAccepted(): void
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertArrayNotHasKey('update_credential', $body);
        self::assertIsString($body['token'] ?? null);

        $this->api('POST', '/api/time-track/v1/updates/desktop/credential/revoke', null, DesktopUpdateCredentials::PREFIX . 'anything');
        self::assertResponseStatusCodeSame(404);

        $refused = $this->updater(DesktopUpdateCredentials::PREFIX . 'anything');
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($body['token']));

        $service = self::getContainer()->get(DesktopUpdateCredentials::class);
        self::assertInstanceOf(DesktopUpdateCredentials::class, $service);
        self::assertFalse($service->isEnabled());
        self::assertNull($service->issueFor($body['token'], null, null));
        self::assertNull($service->issueForSession($body['token'], null), 'the host API too');
        self::assertSame(0, $service->revokeForDevice((string) $this->user->getId(), 'device', null));
        self::assertFalse($service->revokePresented(DesktopUpdateCredentials::PREFIX . 'anything', null));
    }

    private function updater(string $bearer): ClientUpdaterAccess|Response
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard->authenticateUpdater(Request::create('/updates', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'REMOTE_ADDR' => '203.0.113.8']));
    }
}
