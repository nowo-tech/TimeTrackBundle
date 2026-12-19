<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Repository\ClientSessionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function hash;

/**
 * Since 2.12.0: desktop update credentials without the device token exchange (no device cascade): a sign-out still
 * keeps the credential, and revoking the device's time session by its id ends it through the token revoker: first (audit
 * ZNE-L3) and with the feature off too (audit ZNE-L2).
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

    public function testRemovingTheDeviceWhileTheFeatureIsOffStillEndsIt(): void
    {
        [$session, $update] = $this->signIn();
        $off                = ServiceCopy::with($this->revoker(), ['updateCredentials' => ServiceCopy::with($this->service(), ['enabled' => false])]);
        self::assertSame(ClientSessionRevocation::Revoked, $off->revokeById($this->sessionId($session), $this->user));

        // Turned on again: the credential of the removed device is gone.
        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(401, $refused->getStatusCode());

        // A store without the device capability never issued one: nothing to do while off.
        self::assertSame(0, ServiceCopy::with($this->service(), ['enabled' => false, 'tokens' => new InMemoryClientTokenRepository()])->revokeForDevice('1', 'device', null));
    }

    public function testAFailureAfterTheCredentialIsDeletedLeavesTheSessionToRevokeAgain(): void
    {
        [$session, $update] = $this->signIn();
        $doctrine           = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $flaky = new class($doctrine) implements ClientSessionRepositoryInterface {
            public bool $fail = true;

            public function __construct(private readonly DoctrineOrmClientTokenRepository $inner)
            {
            }

            public function findSessionById(string $sessionId): ?ClientSessionRecord
            {
                return $this->inner->findSessionById($sessionId);
            }

            public function removeSessionById(string $sessionId): int
            {
                if ($this->fail) {
                    $this->fail = false;

                    throw new TransientStorageFailure(1);
                }

                return $this->inner->removeSessionById($sessionId);
            }
        };
        $revoker = ServiceCopy::with($this->revoker(), ['sessions' => $flaky]);

        try {
            $revoker->revokeById($this->sessionId($session), $this->user);
            self::fail('the first attempt fails');
        } catch (TransientStorageFailure) {
        }
        $refused = $this->updater($update);
        self::assertInstanceOf(Response::class, $refused, 'the credential went first');
        self::assertSame(401, $refused->getStatusCode());
        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($this->sessionId($session), $this->user), 'the retry finds the session');
    }

    private function sessionId(string $session): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM time_track_client_tokens WHERE token_hash = ?', [hash('sha256', $session)]);
    }

    private function revoker(): ClientTokenRevoker
    {
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);

        return $revoker;
    }

    private function service(): DesktopUpdateCredentials
    {
        $service = self::getContainer()->get(DesktopUpdateCredentials::class);
        self::assertInstanceOf(DesktopUpdateCredentials::class, $service);

        return $service;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function signIn(): array
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsString($body['token'] ?? null);
        self::assertIsString($body['update_credential'] ?? null);

        return [$body['token'], $body['update_credential']];
    }

    private function updater(string $bearer): ClientUpdaterAccess|Response
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard->authenticateUpdater(Request::create('/updates', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer, 'REMOTE_ADDR' => '203.0.113.9']));
    }
}
