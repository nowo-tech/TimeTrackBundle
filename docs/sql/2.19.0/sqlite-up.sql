-- TimeTrackBundle 2.19.0, SQLite 3.35+ (default table prefix). How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten. ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens ADD COLUMN sign_in_method VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD COLUMN sign_in_method VARCHAR(32) DEFAULT NULL;
COMMIT;
