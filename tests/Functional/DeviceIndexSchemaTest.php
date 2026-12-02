<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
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
 * Since 2.10.0 (audit ZHP-L1): the reference migrations of docs/sql/2.10.0 match the mapping on every platform (down
 * drops the device index of the client tokens and keeps every token, up is exactly the 2.10 mapping), are carried by
 * UPGRADING and the demo migration.
 */
final class DeviceIndexSchemaTest extends FunctionalTestCase
{
    public function testTheReferenceMigrationsMatchTheMapping(): void
    {
        $em   = $this->entityManager();
        $conn = $em->getConnection();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueToken($this->user, ClientType::Desktop);
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'c', 'chat', ['chat:read'], 'dev', 'Laptop');
        self::assertTrue($conn->createSchemaManager()->introspectTable('time_track_client_tokens')->hasIndex('time_track_client_tokens_device_idx'));

        self::runScripts($conn, 'down');
        self::assertFalse($conn->createSchemaManager()->introspectTable('time_track_client_tokens')->hasIndex('time_track_client_tokens_device_idx'));
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens'), 'no token is dropped');

        self::runScripts($conn, 'up');
        ScopeKeyCollation::apply($conn);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'the up script is exactly the 2.10 mapping');
    }

    public function testTheDemoMigrationAndUpgradingCarryTheReferenceStatements(): void
    {
        $root      = dirname(__DIR__, 2);
        $migration = str_replace("\\'", "'", (string) file_get_contents($root . '/demo/symfony8/migrations/Version20261202000000.php'));
        $upgrading = (string) file_get_contents($root . '/docs/UPGRADING.md');
        foreach (['mysql-up.sql', 'mysql-down.sql', 'mariadb-up.sql', 'mariadb-down.sql', 'postgresql-up.sql', 'postgresql-down.sql', 'sqlite-up.sql', 'sqlite-down.sql'] as $file) {
            foreach (AllocationSchema::statementsOf($root . '/docs/sql/2.10.0/' . $file) as $statement) {
                self::assertStringContainsString($statement . ';', $upgrading, $file);
                if (str_starts_with($file, 'mysql')) {
                    self::assertStringContainsString("addSql('" . $statement . "')", $migration, $file);
                }
            }
        }
    }

    /**
     * Runs the 2.10.0 reference script of the platform (the schema tests of earlier versions that rebuild the client
     * tokens' device key roll it back first and apply it again last).
     */
    public static function runScripts(Connection $connection, string $direction): void
    {
        foreach (AllocationSchema::statements($connection, $direction, '2.10.0') as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
