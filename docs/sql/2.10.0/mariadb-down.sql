-- TimeTrackBundle 2.10.0 rollback to 2.9, MariaDB 10.6+ / 11.4. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's.
DROP INDEX time_track_client_tokens_device_idx ON time_track_client_tokens;
