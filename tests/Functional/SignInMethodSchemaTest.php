<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Support\AllocationSchema;
use Nowo\TimeTrackBundle\Tests\Support\ScopeKeyCollation;

use function dirname;
use function file_get_contents;
use function str_replace;
use function str_starts_with;

/**
 * Since 2.19.0 (Beacon #160): the reference migrations of docs/sql/2.19.0 match the mapping on every platform (down drops
 * the sign-in method of client tokens and device requests, up is exactly the 2.19 mapping, older rows keep NULL), and
 * they are carried by UPGRADING and the demo migration. CI runs it on SQLite, MySQL 8.0 / 8.4, MariaDB 10.6 / 11.4 /
 * 11.8 and PostgreSQL 16, with doctrine/dbal 4 and (job "Load readiness") 3.
 */
final class SignInMethodSchemaTest extends FunctionalTestCase
{
    private const VERSION = '2.19.0';

    protected static function timeTrackConfig(): array
    {
        return ['client_api' => ['device_flow' => ['enabled' => true]]];
    }

    public function testTheReferenceMigrationsMatchTheMapping(): void
    {
        $em   = $this->entityManager();
        $conn = $em->getConnection();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);
        $auth->issueToken($this->user, ClientType::Desktop);
        $devices->start(ClientType::Desktop, 'Laptop');
        $this->clearEntityManagers();

        $this->runScripts($conn, 'down');
        $schema = $conn->createSchemaManager();
        self::assertFalse($schema->introspectTable('time_track_client_tokens')->hasColumn('sign_in_method'));
        self::assertFalse($schema->introspectTable('time_track_device_codes')->hasColumn('sign_in_method'));
        self::assertCount(1, $conn->fetchFirstColumn('SELECT id FROM time_track_client_tokens'), 'no token is dropped');
        self::assertCount(1, $conn->fetchFirstColumn('SELECT id FROM time_track_device_codes'), 'no request is dropped');

        $this->runScripts($conn, 'up');
        ScopeKeyCollation::apply($conn);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'the up script is exactly the 2.19 mapping');
        self::assertSame([null], $conn->fetchFirstColumn('SELECT sign_in_method FROM time_track_client_tokens'), 'older sessions are unknown');
        self::assertSame([null], $conn->fetchFirstColumn('SELECT sign_in_method FROM time_track_device_codes'), 'older requests are unknown');
    }

    public function testTheDemoMigrationAndUpgradingCarryTheReferenceStatements(): void
    {
        $root      = dirname(__DIR__, 2);
        $migration = str_replace("\\'", "'", (string) file_get_contents($root . '/demo/symfony8/migrations/Version20270102000000.php'));
        $upgrading = (string) file_get_contents($root . '/docs/UPGRADING.md');
        foreach (['mysql-up.sql', 'mysql-down.sql', 'mariadb-up.sql', 'mariadb-down.sql', 'postgresql-up.sql', 'postgresql-down.sql', 'sqlite-up.sql', 'sqlite-down.sql'] as $file) {
            $statements = AllocationSchema::statementsOf($root . '/docs/sql/' . self::VERSION . '/' . $file);
            self::assertNotSame([], $statements, $file);
            foreach ($statements as $statement) {
                self::assertStringContainsString($statement . ';', $upgrading, $file);
                if (str_starts_with($file, 'mysql')) {
                    self::assertStringContainsString("addSql('" . $statement . "')", $migration, $file);
                }
            }
        }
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
        foreach (AllocationSchema::statementsOf(dirname(__DIR__, 2) . '/docs/sql/' . self::VERSION . '/' . $name . '-' . $direction . '.sql') as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
