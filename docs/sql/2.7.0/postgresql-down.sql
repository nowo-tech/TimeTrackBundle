-- TimeTrackBundle 2.7.0 rollback to 2.6, PostgreSQL 16. Drops the offered families: a pending multi-family request becomes a request for its first family only (2.6 behaviour). Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_device_codes DROP COLUMN families;
COMMIT;
