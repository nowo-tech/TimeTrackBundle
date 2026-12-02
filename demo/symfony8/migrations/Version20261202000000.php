<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TimeTrackBundle 2.10.0 device-scoped locking read (audit ZHP-L1; reference migration for hosts, MySQL; the same
 * statements as docs/sql/2.10.0/mysql-up.sql and mysql-down.sql): one index on the device key and the owner of the client
 * tokens, so that ending one device locks only that device's rows. Additive; run it before deploying 2.10.0.
 */
final class Version20261202000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TimeTrackBundle 2.10.0: device index of the client tokens';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id) ALGORITHM=INPLACE LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX time_track_client_tokens_device_idx ON time_track_client_tokens');
    }
}
