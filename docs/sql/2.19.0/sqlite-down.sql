-- TimeTrackBundle 2.19.0 rollback to 2.18, SQLite 3.35+. Drops how a client session was started (2.19 code needs the columns: roll the code back first). Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN sign_in_method;
ALTER TABLE time_track_device_codes DROP COLUMN sign_in_method;
COMMIT;
