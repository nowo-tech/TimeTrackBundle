-- TimeTrackBundle 2.7.0 rollback to 2.6, MariaDB 10.6+ / 11.4. Drops the offered families: a pending multi-family request becomes a request for its first family only (2.6 behaviour); a request whose other families were approved but not fetched loses them (the device signs in again for them).
ALTER TABLE time_track_device_codes DROP families;
