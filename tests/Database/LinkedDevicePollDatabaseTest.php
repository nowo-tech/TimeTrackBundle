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
use function str_starts_with;
use function stream_get_contents;
use function trim;
use function usleep;

use const PHP_BINARY;

/**
 * 2.13.0 (audit ZOD-L1), on a real server (skipped on SQLite): a device revoked by one request while another request
 * fetches the token of its approved request. The poll waits for the lock of the device's time session, then finds the
 * session gone and issues nothing; when the revocation is rolled back, the poll issues the token. Since 2.14.0 (audit
 * ZOD-v-L2) also a revocation through another `time` session of the device while the poll writes its token.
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
                        'vault' => ['label' => 'Vault', 'scopes' => ['vault:read' => 'List'], 'exchange' => 'denied'],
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
        $asked   = array_map(static fn (string $family): DeviceScopeRequest => new DeviceScopeRequest($family, [$family === 'vault' ? 'vault:read' : 'chat:read']), $families);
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

    /**
     * 2.14.0 (audit ZOD-v-L2): a device with two `time` sessions. A poll locks one of them and waits, inside its unit,
     * to write the token (another transaction holds the owner's row, which the token's foreign key needs); meanwhile the
     * person revokes the device through one of the sessions. On PostgreSQL READ COMMITTED a revocation through the other
     * session waited for the poll inside its locking read of the device, which then did not return the new token: the
     * device ended and the token stayed valid. Each session in turn; a revocation that ended the device leaves no token.
     * On MySQL / MariaDB the revocation may fail with a deadlock instead: then it changed nothing.
     */
    #[DataProvider('timeSessions')]
    public function testARevocationEndsTheTokenThatAPollIsWriting(int $through): void
    {
        $this->login();
        $connection = $this->entityManager()->getConnection();
        $firstTime  = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'");
        $devices    = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
        $owner = (string) $this->user->getId();

        // A second time session of the same device (a second sign-in linked to the first).
        $second = $devices->startFamilies(ClientType::Desktop, 'Laptop', [new DeviceScopeRequest('time', ['timer:read'])], null, $firstTime, $owner);
        $devices->approve($this->request($second->deviceCode), $this->user, null, ['time']);
        self::assertNull($devices->poll($second->deviceCode, null, 'time')->error);
        /** @var list<string> $times */
        $times = $connection->fetchFirstColumn("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time' ORDER BY id");
        self::assertCount(2, $times);

        $grant = $devices->startFamilies(ClientType::Desktop, 'Laptop', [new DeviceScopeRequest('vault', ['vault:read'])], null, $firstTime, $owner);
        $devices->approve($this->request($grant->deviceCode), $this->user, null, ['vault'], ['vault']);

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        try {
            $table = $this->entityManager()->getClassMetadata($this->user::class)->getTableName();
            $blocker->fetchOne('SELECT id FROM ' . $table . ' WHERE id = ? FOR UPDATE', [$owner]);
            $poll = $this->worker([$grant->deviceCode, 'vault']);
            usleep(3_000_000); // The poll locked a time session and waits to insert the token.
            $revocation = $this->worker(['--revoke', $times[$through], $owner]);
            usleep(3_000_000); // The revocation waits for the poll's lock.
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }
        [$polled, $pollErrors]    = $this->answer($poll);
        [$revoked, $revokeErrors] = $this->answer($revocation);
        $postgres                 = str_starts_with(FunctionalKernel::databaseUrl(), 'postgres');

        self::assertContains($polled, ['issued', 'expired_token'], $pollErrors);
        self::assertContains($revoked, $postgres ? ['true'] : ['true', 'transient'], $revokeErrors);
        if ($revoked === 'true') {
            self::assertSame(0, $this->vaultTokens(), 'the device ended: no token of it is left');
            self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'time'"));
        } else {
            self::assertSame(2, (int) $connection->fetchOne("SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = 'time'"), 'a failed revocation changed nothing');
        }
    }

    /**
     * 2.14.0 (audit ZPF-L1): "sign out everywhere" while a poll writes the token of a request the device linked (the poll
     * holds the device's time session and waits for the owner's row). On PostgreSQL READ COMMITTED the locking read of
     * the person's tokens waited for the time session and then did not return the new token: the person was signed out
     * everywhere and that token stayed valid. Now nothing is left; on MySQL / MariaDB a deadlock may end the call instead,
     * with nothing deleted.
     *
     * @param non-empty-list<string> $families
     */
    #[DataProvider('families')]
    public function testSigningOutEverywhereEndsTheTokenThatAPollIsWriting(array $families): void
    {
        $this->login();
        $connection = $this->entityManager()->getConnection();
        $timeId     = (string) $connection->fetchOne("SELECT id FROM time_track_client_tokens WHERE scope_family = 'time'");
        $devices    = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
        $owner = (string) $this->user->getId();
        $asked = array_map(static fn (string $family): DeviceScopeRequest => new DeviceScopeRequest($family, [$family === 'vault' ? 'vault:read' : 'chat:read']), $families);
        $grant = $devices->startFamilies(ClientType::Desktop, 'Laptop', $asked, null, $timeId, $owner);
        $devices->approve($this->request($grant->deviceCode), $this->user, null, $families, ['vault']);

        $blocker = $this->otherConnection();
        $blocker->beginTransaction();
        try {
            $table = $this->entityManager()->getClassMetadata($this->user::class)->getTableName();
            $blocker->fetchOne('SELECT id FROM ' . $table . ' WHERE id = ? FOR UPDATE', [$owner]);
            $poll = $this->worker([$grant->deviceCode, 'vault']);
            usleep(3_000_000); // The poll locked the time session and waits to insert the token.
            $all = $this->worker(['--all', $owner]);
            usleep(3_000_000); // "Sign out everywhere" waits for the poll's lock.
        } finally {
            $blocker->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays another request's transaction)
            $blocker->close();
        }
        [$polled, $pollErrors] = $this->answer($poll);
        [$signedOut, $errors]  = $this->answer($all);
        $postgres              = str_starts_with(FunctionalKernel::databaseUrl(), 'postgres');

        self::assertContains($polled, ['issued', 'expired_token'], $pollErrors);
        self::assertMatchesRegularExpression($postgres ? '/^n=\d+$/' : '/^(n=\d+|transient)$/', $signedOut, $errors);
        $left = (int) $connection->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens');
        if ($signedOut === 'transient') {
            self::assertGreaterThan(0, $left, 'a failed call deleted nothing');
        } else {
            self::assertSame(0, $left, 'signed out everywhere: no token of the person is left');
        }
    }

    /**
     * @return iterable<string, array{non-empty-list<string>}>
     */
    public static function families(): iterable
    {
        yield 'one family' => [['vault']];
        yield 'several' => [['chat', 'vault']];
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function timeSessions(): iterable
    {
        yield 'through the first time session' => [0];
        yield 'through the second time session' => [1];
    }

    private function request(string $deviceCode): DeviceAuthorization
    {
        $this->clearEntityManagers();
        $request = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($deviceCode)]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);

        return $request;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function worker(array $arguments): array
    {
        $pipes = [];
        // @phpstan-ignore-next-line (a test helper: the worker ends after one call, and the CI step has a timeout)
        $process = proc_open([PHP_BINARY, __DIR__ . '/device-poll-worker.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['TIME_TRACK_TEST_DATABASE_URL' => FunctionalKernel::databaseUrl()] + getenv());
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int, resource>} $worker
     *
     * @return array{0: string, 1: string} The answer and the error output
     */
    private function answer(array $worker): array
    {
        [$process, $pipes] = $worker;
        $answer            = trim((string) stream_get_contents($pipes[1]));
        $errors            = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$answer, $errors];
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
