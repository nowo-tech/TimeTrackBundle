<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\PersonalData;

/**
 * Since 1.35.0: what {@see TimeTrackPersonalDataInterface::erase()} changed, as counts (the bundle logs counts only).
 */
final readonly class TimeTrackErasureResult
{
    /**
     * @param int $clientSessions Client sessions deleted (the apps are signed out)
     * @param int $deviceSignIns Device sign-in requests deleted
     * @param int $monitoringUploads Monitoring upload intents deleted (the evidence files live in the host's store)
     * @param int $monitoringAcknowledgements Monitoring notice acknowledgements deleted
     * @param int $entriesAnonymised Entries anonymised (owned ones with {@see TimeEntryErasure::Anonymise}, plus those under the former reference)
     * @param int $entriesCleared Entries whose description, note or (since 1.40.1) other free-text metadata was cleared ({@see TimeEntryErasure::FreeText})
     * @param int $calendarConnectionsKept Calendar connections left for `CalendarConnectionService::revokeAllFor()` (it revokes the host grant first)
     * @param int $revisionActorsErased Since 2.5.0: entry revisions whose actor (the user) was cleared; the rows are kept
     * @param int $revisionTextsErased Since 2.5.0 (audit ZEL-TT-M2): revisions of the user's entries whose note / description texts and reason were erased (the void reasons of those entries are cleared too)
     * @param int $revisionReasonsErased Since 2.5.1 (audit ZEL-v-I1): revisions the user made (on anyone's entry) whose reason was cleared; counted before the texts above, so a revision of the user's own entry may be in both
     */
    public function __construct(
        public int $clientSessions,
        public int $deviceSignIns,
        public int $monitoringUploads,
        public int $monitoringAcknowledgements,
        public int $entriesAnonymised,
        public int $entriesCleared,
        public int $calendarConnectionsKept,
        public int $revisionActorsErased = 0,
        public int $revisionTextsErased = 0,
        public int $revisionReasonsErased = 0,
    ) {
    }
}
