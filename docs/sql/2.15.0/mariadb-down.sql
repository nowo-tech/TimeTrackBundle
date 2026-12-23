-- TimeTrackBundle 2.15.0 rollback to 2.14, MariaDB 10.6+ / 11.4. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first).
ALTER TABLE time_track_client_tokens DROP origin_issued_at;
