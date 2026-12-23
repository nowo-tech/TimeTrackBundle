-- TimeTrackBundle 2.15.0 rollback to 2.14, SQLite 3.35+. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first). Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN origin_issued_at;
COMMIT;
