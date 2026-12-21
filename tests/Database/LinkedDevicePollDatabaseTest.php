<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Functional\FunctionalTestCase;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_map;
use function fclose;
use function getenv;
use function in_array;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function trim;
use function usleep;

use const PHP_BINARY;

/**
 * 2.13.0 (audit ZOD-L1), on a real server (skipped on SQLite): a device revoked by one request while another request
 * fetches the token of its approved request. The poll waits for the lock of the device's time session, then finds the
 * session gone and issues nothing; when the revocation is rolled back, the poll issues the token.
 */
final class LinkedDevicePollDatabaseTest extends FunctionalTestCase
{
    public static function kernel(): FunctionalKernel
    {
        return new FunctionalKernel([
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true],
                    'scope_families' => [
                        'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']],
                        'vault' => ['label' => 'Vault', 'scopes' => ['vault:list' => 'List'], 'exchange' => 'denied'],
                    ],
                ],
                'credential_issuer' => RecordingFamilyCredentialMinter::class,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return self::kernel();
    }

    protected function setUp(): void
    {
        if (FunctionalKernel::databaseUrl() === 'sqlite:///:memory:') {
            self::markTestSkipped('Set TIME_TRACK_TEST_DATABASE_URL to a MySQL, MariaDB or PostgreSQL database.');
        }
        parent::setUp();
    }

    /**
     * @param non-empty-list<string> $families
     */
    #[DataProvider('cases')]
    public function testAPollWaitsForTheRevocationOfItsDevice(array $families, bool $revoked): void
    {
        $this->login();
        $connection = $this->entityManager()->getConnection();
        $timeId     = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'");
        $devices    = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
        $asked   = array_map(static fn (string $family): DeviceScopeRequest => new DeviceScopeRequest($family, [$family === 'vault' ? 'vault:list' : 'chat:read']), $families);
        $grant   = $devices->startFamilies(ClientType::Desktop, 'Laptop', $asked, null, $timeId, (string) $this->user->getId());
        $request = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($grant->deviceCode)]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);
        $devices->approve($request, $this->user, null, $families, in_array('vault', $families, true) ? ['vault'] : []);

        // The revocation, as the device cascade does it: the time session's row lock, its deletion, not committed yet.
        $revocation = $this->otherConnection();
        $revocation->beginTransaction();
        try {
            $revocation->fetchOne('SELECT id FROM time_track_client_tokens WHERE id = ? FOR UPDATE', [$timeId]);
            $revocation->executeStatement('DELETE FROM time_track_client_tokens WHERE id = ?', [$timeId]);
            $pipes = [];
            // @phpstan-ignore-next-line (a test helper: the worker ends after one call, and the CI step has a timeout)
            $process = proc_open([PHP_BINARY, __DIR__ . '/device-poll-worker.php', $grant->deviceCode, 'vault'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['TIME_TRACK_TEST_DATABASE_URL' => FunctionalKernel::databaseUrl()] + getenv());
            self::assertIsResource($process);
            usleep(3_000_000); // The worker booted its kernel and waits for the lock.
            self::assertSame(0, $this->vaultTokens(), 'nothing is issued while the revocation is undecided');
            if ($revoked) {
                $revocation->commit();
            } else {
                $revocation->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            }
        } finally {
            $revocation->close();
        }
        $answer = trim((string) stream_get_contents($pipes[1]));
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame($revoked ? 'expired_token' : 'issued', $answer, $errors);
        self::assertSame($revoked ? 0 : 1, $this->vaultTokens());
    }

    /**
     * @return iterable<string, array{non-empty-list<string>, bool}>
     */
    public static function cases(): iterable
    {
        yield 'one family, revoked' => [['vault'], true];
        yield 'one family, rolled back' => [['vault'], false];
        yield 'several, revoked' => [['chat', 'vault'], true];
        yield 'several, rolled back' => [['chat', 'vault'], false];
    }

    private function vaultTokens(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'vault'");
    }

    private function otherConnection(): Connection
    {
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse(FunctionalKernel::databaseUrl());

        return DriverManager::getConnection($params);
    }
}
