-- TimeTrackBundle 2.10.0 rollback to 2.9, SQLite 3.35+. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's. Run with the sqlite3 CLI.
.bail on
DROP INDEX time_track_client_tokens_device_idx;
