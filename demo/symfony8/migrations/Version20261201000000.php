<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TimeTrackBundle 2.7.0 multi-family device approval (reference migration for hosts, MySQL; the same statements as
 * docs/sql/2.7.0/mysql-up.sql and mysql-down.sql): the families one device request offers. The rollback turns a pending
 * multi-family request into a request for its first family.
 */
final class Version20261201000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TimeTrackBundle 2.7.0: families offered by one device request';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_device_codes ADD families JSON DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_device_codes DROP families');
    }
}
