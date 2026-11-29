-- TimeTrackBundle 2.5.0 rollback to 2.4, SQLite 3.35+. Rolling back drops the revisions (the history of every correction, void and unvoid) and the marks, and makes every voided entry count again: export the revisions first if you may come back. Run with the sqlite3 CLI.
.bail on
BEGIN;
DROP TABLE time_track_entry_revisions;
ALTER TABLE time_track_entries DROP COLUMN correction_count;
ALTER TABLE time_track_entries DROP COLUMN corrected_by;
ALTER TABLE time_track_entries DROP COLUMN corrected_at;
ALTER TABLE time_track_entries DROP COLUMN void_reason;
ALTER TABLE time_track_entries DROP COLUMN voided_by;
ALTER TABLE time_track_entries DROP COLUMN voided_at;
COMMIT;
