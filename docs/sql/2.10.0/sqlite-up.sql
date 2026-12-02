-- TimeTrackBundle 2.10.0, SQLite 3.35+ (default table prefix). Device-scoped locking read of the device cascade (audit ZHP-L1): one secondary index on the device key and the owner of every client token, so that revoking one device locks only that device's rows. Additive: no column, no row rewritten; run it before deploying 2.10.0 (without it the bundle stays correct, only more contended). Run with the sqlite3 CLI.
.bail on
CREATE INDEX time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id);
