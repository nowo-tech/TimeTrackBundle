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
use Nowo\TimeTrackBundle\Tests\Support\AllocationSchema;
use Nowo\TimeTrackBundle\Tests\Support\ScopeKeyCollation;

use function dirname;
use function file_get_contents;
use function str_replace;
use function str_starts_with;

/**
 * Since 2.15.0 (audit ZPH-1): the reference migrations of docs/sql/2.15.0 match the mapping on every platform (down
 * drops the carried start of the device's session, up is exactly the 2.15 mapping, older rows keep NULL), and they are
 * carried by UPGRADING and the demo migration.
 */
final class SessionOriginSchemaTest extends FunctionalTestCase
{
    public function testTheReferenceMigrationsMatchTheMapping(): void
    {
        $em   = $this->entityManager();
        $conn = $em->getConnection();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueToken($this->user, ClientType::Desktop);
        $this->clearEntityManagers();

        $this->runScripts($conn, 'down');
        self::assertFalse($conn->createSchemaManager()->introspectTable('time_track_client_tokens')->hasColumn('origin_issued_at'));
        self::assertCount(1, $conn->fetchFirstColumn('SELECT id FROM time_track_client_tokens'), 'no token is dropped');

        $this->runScripts($conn, 'up');
        ScopeKeyCollation::apply($conn);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'the up script is exactly the 2.15 mapping');
        self::assertSame([null], $conn->fetchFirstColumn('SELECT origin_issued_at FROM time_track_client_tokens'), 'older rows count from their issue time');
    }

    public function testTheDemoMigrationAndUpgradingCarryTheReferenceStatements(): void
    {
        $root      = dirname(__DIR__, 2);
        $migration = str_replace("\\'", "'", (string) file_get_contents($root . '/demo/symfony8/migrations/Version20261223000000.php'));
        $upgrading = (string) file_get_contents($root . '/docs/UPGRADING.md');
        foreach (['mysql-up.sql', 'mysql-down.sql', 'mariadb-up.sql', 'mariadb-down.sql', 'postgresql-up.sql', 'postgresql-down.sql', 'sqlite-up.sql', 'sqlite-down.sql'] as $file) {
            foreach (AllocationSchema::statementsOf($root . '/docs/sql/2.15.0/' . $file) as $statement) {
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
        foreach (AllocationSchema::statementsOf(dirname(__DIR__, 2) . '/docs/sql/2.15.0/' . $name . '-' . $direction . '.sql') as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
