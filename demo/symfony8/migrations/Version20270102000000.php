<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TimeTrackBundle 2.19.0 sign-in method of client sessions (reference migration for hosts, MySQL; the same statements as
 * docs/sql/2.19.0/mysql-up.sql and mysql-down.sql): how a client session was started, on the client tokens and on the
 * device requests. Existing rows keep NULL (listed and exported as unknown).
 */
final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TimeTrackBundle 2.19.0: sign-in method of client sessions and device requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT');
        $this->addSql('ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_client_tokens DROP sign_in_method');
        $this->addSql('ALTER TABLE time_track_device_codes DROP sign_in_method');
    }
}
