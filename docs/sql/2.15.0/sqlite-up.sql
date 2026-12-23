-- TimeTrackBundle 2.15.0, SQLite 3.35+ (default table prefix). Session windows per scope family (Beacon spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten. ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens ADD COLUMN origin_issued_at DATETIME DEFAULT NULL;
COMMIT;
