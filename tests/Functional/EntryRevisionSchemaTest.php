<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Tests\Support\AllocationSchema;
use Nowo\TimeTrackBundle\Tests\Support\ScopeKeyCollation;

use function dirname;
use function file_get_contents;
use function str_replace;
use function str_starts_with;

/**
 * Since 2.5.0: the reference migrations of docs/sql/2.5.0 match the mapping on every platform (down removes the marks
 * and the revisions table and keeps every entry, up is exactly the 2.5 mapping and reads every older entry as counting
 * and never corrected), and are carried by UPGRADING and the demo migration.
 */
final class EntryRevisionSchemaTest extends FunctionalTestCase
{
    public function testTheReferenceMigrationsMatchTheMappingAndKeepEveryEntry(): void
    {
        $em    = $this->entityManager();
        $conn  = $em->getConnection();
        $start = new DateTimeImmutable('2026-11-20 09:00:00');
        $em->persist(new TimeEntry($this->user, 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web));
        $em->flush();
        $this->clearEntityManagers();

        $this->runScripts($conn, 'down');
        self::assertFalse($conn->createSchemaManager()->tablesExist(['time_track_entry_revisions']));
        $entries = $conn->createSchemaManager()->introspectTable('time_track_entries');
        foreach (['voided_at', 'voided_by', 'void_reason', 'corrected_at', 'corrected_by', 'correction_count'] as $column) {
            self::assertFalse($entries->hasColumn($column), $column);
        }
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entries'), 'the rollback keeps every entry');

        $this->runScripts($conn, 'up');
        ScopeKeyCollation::apply($conn);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'the up script is exactly the 2.5 mapping');
        self::assertSame(['0', null], [(string) $conn->fetchOne('SELECT correction_count FROM time_track_entries'), $conn->fetchOne('SELECT voided_at FROM time_track_entries')], 'an older entry counts and was never corrected');
    }

    public function testTheDemoMigrationAndUpgradingCarryTheReferenceStatements(): void
    {
        $root      = dirname(__DIR__, 2);
        $migration = str_replace("\\'", "'", (string) file_get_contents($root . '/demo/symfony8/migrations/Version20261129000000.php'));
        $upgrading = (string) file_get_contents($root . '/docs/UPGRADING.md');
        foreach (['mysql-up.sql', 'mysql-down.sql', 'mariadb-up.sql', 'postgresql-up.sql', 'sqlite-up.sql'] as $file) {
            foreach (AllocationSchema::statementsOf($root . '/docs/sql/2.5.0/' . $file) as $statement) {
                if ($statement === 'BEGIN' || $statement === 'COMMIT') {
                    continue;
                }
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
        foreach (AllocationSchema::statementsOf(dirname(__DIR__, 2) . '/docs/sql/2.5.0/' . $name . '-' . $direction . '.sql') as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
