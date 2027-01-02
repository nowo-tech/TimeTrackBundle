-- TimeTrackBundle 2.19.0, PostgreSQL 16 / 17 (default table prefix). How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten. Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL;
COMMIT;
