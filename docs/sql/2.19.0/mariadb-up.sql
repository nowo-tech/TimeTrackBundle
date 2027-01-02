-- TimeTrackBundle 2.19.0, MariaDB 10.6+ / 11.4, default table prefix. How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten.
ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
