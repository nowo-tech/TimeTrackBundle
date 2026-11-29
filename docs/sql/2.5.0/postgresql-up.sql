-- TimeTrackBundle 2.5.0, PostgreSQL 16 (default table prefix). Void and correction marks of entries (desktop request UXA-20; tracked time is never deleted): six columns on the entries (nullable, or a count defaulting to 0; no row is rewritten) and the append-only revisions table (one row per correction, void or unvoid; the rows go only with their entry). Adding a nullable column, or one with a constant default, is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_entries ADD voided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE time_track_entries ADD voided_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD void_reason VARCHAR(255) DEFAULT NULL;
ALTER TABLE time_track_entries ADD corrected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE time_track_entries ADD corrected_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD correction_count INT DEFAULT 0 NOT NULL;
CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, actor_erased BOOLEAN DEFAULT false NOT NULL, seq INT NOT NULL, kind VARCHAR(16) NOT NULL, changes JSON NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_entry_revisions_actor ON time_track_entry_revisions (actor_ref);
CREATE UNIQUE INDEX uniq_time_track_entry_revisions_seq ON time_track_entry_revisions (entry_id, seq);
CREATE INDEX IDX_F6D814CBA364942 ON time_track_entry_revisions (entry_id);
ALTER TABLE time_track_entry_revisions ADD CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE NOT DEFERRABLE;
COMMIT;
