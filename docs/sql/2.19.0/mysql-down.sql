-- TimeTrackBundle 2.19.0 rollback to 2.18, MySQL 8.4. Drops how a client session was started (2.19 code needs the columns: roll the code back first).
ALTER TABLE time_track_client_tokens DROP sign_in_method;
ALTER TABLE time_track_device_codes DROP sign_in_method;
