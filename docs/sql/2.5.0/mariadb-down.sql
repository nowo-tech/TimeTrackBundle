-- TimeTrackBundle 2.5.0 rollback to 2.4, MariaDB 10.6+ / 11.4. Rolling back drops the revisions (the history of every correction, void and unvoid) and the marks, and makes every voided entry count again: export the revisions first if you may come back.
DROP TABLE time_track_entry_revisions;
ALTER TABLE time_track_entries DROP voided_at, DROP voided_by, DROP void_reason, DROP corrected_at, DROP corrected_by, DROP correction_count;
