-- TimeTrackBundle 2.10.0 rollback to 2.9, PostgreSQL 16. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's. Run with psql.
\set ON_ERROR_STOP on
DROP INDEX CONCURRENTLY IF EXISTS time_track_client_tokens_device_idx;
