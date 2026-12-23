<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TimeTrackBundle 2.15.0 session windows per scope family (reference migration for hosts, MySQL; the same statements as
 * docs/sql/2.15.0/mysql-up.sql and mysql-down.sql): the start of the device's session of a family, carried by the
 * tokens the device token exchange mints. Existing rows keep NULL (their issue time counts).
 */
final class Version20261223000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TimeTrackBundle 2.15.0: start of the device session carried by exchanged client tokens';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_client_tokens ADD origin_issued_at DATETIME DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_client_tokens DROP origin_issued_at');
    }
}
