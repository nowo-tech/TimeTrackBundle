<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Support\AllocationSchema;
use Nowo\TimeTrackBundle\Tests\Support\ScopeKeyCollation;

use function dirname;
use function file_get_contents;
use function str_replace;
use function str_starts_with;

/**
 * Since 2.7.0: the reference migrations of docs/sql/2.7.0 match the mapping on every platform (down drops the offered
 * families, up is exactly the 2.7 mapping), are carried by UPGRADING and the demo migration; and the sliding expiry is
 * one conditional update on the real platform.
 */
final class DeviceFamiliesSchemaTest extends FunctionalTestCase
{
    public function testTheReferenceMigrationsMatchTheMapping(): void
    {
        $em      = $this->entityManager();
        $conn    = $em->getConnection();
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
        $devices->startFamilies(ClientType::Desktop, 'Laptop', [new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read'])]);
        $devices->start(ClientType::Desktop, 'Single');
        $this->clearEntityManagers();

        $this->runScripts($conn, 'down');
        self::assertFalse($conn->createSchemaManager()->introspectTable('time_track_device_codes')->hasColumn('families'));
        self::assertCount(2, $conn->fetchFirstColumn('SELECT id FROM time_track_device_codes'), 'no request is dropped');

        $this->runScripts($conn, 'up');
        ScopeKeyCollation::apply($conn);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'the up script is exactly the 2.7 mapping');
        self::assertSame([null, null], $conn->fetchFirstColumn('SELECT families FROM time_track_device_codes'), 'older rows are single-family requests');
    }

    public function testTheDemoMigrationAndUpgradingCarryTheReferenceStatements(): void
    {
        $root      = dirname(__DIR__, 2);
        $migration = str_replace("\\'", "'", (string) file_get_contents($root . '/demo/symfony8/migrations/Version20261201000000.php'));
        $upgrading = (string) file_get_contents($root . '/docs/UPGRADING.md');
        foreach (['mysql-up.sql', 'mysql-down.sql', 'mariadb-up.sql', 'postgresql-up.sql', 'sqlite-up.sql'] as $file) {
            foreach (AllocationSchema::statementsOf($root . '/docs/sql/2.7.0/' . $file) as $statement) {
                self::assertStringContainsString($statement . ';', $upgrading, $file);
                if (str_starts_with($file, 'mysql')) {
                    self::assertStringContainsString("addSql('" . $statement . "')", $migration, $file);
                }
            }
        }
    }

    public function testTheSlidingExpiryIsOneConditionalUpdate(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $issued = $auth->issueToken($this->user, ClientType::Desktop);
        $conn   = $this->entityManager()->getConnection();
        $id     = (string) $conn->fetchOne('SELECT id FROM time_track_client_tokens WHERE token_hash = ?', [ClientAuthService::hashToken($issued['token'])]);
        $tokens = new DoctrineOrmClientTokenRepository($this->bundleEntityManager());
        $now    = new DateTimeImmutable('now');
        $expiry = (string) $conn->fetchOne('SELECT expires_at FROM time_track_client_tokens WHERE id = ?', [$id]);

        self::assertFalse($tokens->slideExpiry($id, $now, $now->modify('+1 minute')), 'never shortened');
        self::assertTrue($tokens->slideExpiry($id, $now, $now->modify('+10 days')));
        self::assertFalse($tokens->slideExpiry($id, $now, $now->modify('+5 days')), 'a parallel smaller value never wins');
        self::assertNotSame($expiry, $conn->fetchOne('SELECT expires_at FROM time_track_client_tokens WHERE id = ?', [$id]));
        self::assertFalse($tokens->slideExpiry($id, $now->modify('+20 days'), $now->modify('+30 days')), 'an expired token never slides');
        $conn->executeStatement('DELETE FROM time_track_client_tokens WHERE id = ?', [$id]);
        self::assertFalse($tokens->slideExpiry($id, $now, $now->modify('+30 days')), 'a revoked (deleted) token never slides');
    }

    private function runScripts(Connection $connection, string $direction): void
    {
        $platform = $connection->getDatabasePlatform();
        $name     = match (true) {
            $platform instanceof MariaDBPlatform       => 'mariadb',
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform    => 'postgresql',
            default                                    => 'sqlite',
        };
        foreach (AllocationSchema::statementsOf(dirname(__DIR__, 2) . '/docs/sql/2.7.0/' . $name . '-' . $direction . '.sql') as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
