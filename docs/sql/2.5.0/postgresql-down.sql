-- TimeTrackBundle 2.5.0 rollback to 2.4, PostgreSQL 16. Rolling back drops the revisions (the history of every correction, void and unvoid) and the marks, and makes every voided entry count again: export the revisions first if you may come back. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
DROP TABLE time_track_entry_revisions;
ALTER TABLE time_track_entries DROP COLUMN voided_at, DROP COLUMN voided_by, DROP COLUMN void_reason, DROP COLUMN corrected_at, DROP COLUMN corrected_by, DROP COLUMN correction_count;
COMMIT;
