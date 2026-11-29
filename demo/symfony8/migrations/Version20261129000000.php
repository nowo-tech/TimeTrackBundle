<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TimeTrackBundle 2.5.0 void and correction marks (reference migration for hosts, MySQL; the same statements as
 * docs/sql/2.5.0/mysql-up.sql and mysql-down.sql): six columns on the entries and the append-only revisions table. The
 * rollback drops the revisions and the marks (every voided entry counts again).
 */
final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TimeTrackBundle 2.5.0: void and correction marks, entry revisions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE time_track_entries ADD voided_at DATETIME DEFAULT NULL, ADD voided_by VARCHAR(191) DEFAULT NULL, ADD void_reason VARCHAR(255) DEFAULT NULL, ADD corrected_at DATETIME DEFAULT NULL, ADD corrected_by VARCHAR(191) DEFAULT NULL, ADD correction_count INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT');
        $this->addSql('CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, actor_erased TINYINT DEFAULT 0 NOT NULL, seq INT NOT NULL, kind VARCHAR(16) NOT NULL, changes JSON NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, INDEX idx_time_track_entry_revisions_actor (actor_ref), UNIQUE INDEX uniq_time_track_entry_revisions_seq (entry_id, seq), INDEX IDX_F6D814CBA364942 (entry_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE time_track_entry_revisions ADD CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE time_track_entry_revisions');
        $this->addSql('ALTER TABLE time_track_entries DROP voided_at, DROP voided_by, DROP void_reason, DROP corrected_at, DROP corrected_by, DROP correction_count');
    }
}
