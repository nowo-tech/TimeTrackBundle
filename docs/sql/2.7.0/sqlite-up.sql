-- TimeTrackBundle 2.7.0, SQLite 3.35+ (default table prefix). Multi-family device approval (Beacon Desktop Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time). ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_device_codes ADD COLUMN families CLOB DEFAULT NULL;
COMMIT;
