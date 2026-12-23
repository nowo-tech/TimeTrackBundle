-- TimeTrackBundle 2.15.0, PostgreSQL 16 (default table prefix). Session windows per scope family (Beacon spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten. Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens ADD origin_issued_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
COMMIT;
