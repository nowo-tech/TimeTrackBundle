-- TimeTrackBundle 2.7.0, PostgreSQL 16 (default table prefix). Multi-family device approval (Beacon Desktop Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time). Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_device_codes ADD families JSON DEFAULT NULL;
COMMIT;
