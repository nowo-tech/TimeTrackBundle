<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Retention;

use InvalidArgumentException;
use Nowo\TransactionContract\TransientStorageFailure;

/**
 * Since 2.6.0: the public port that erases what the revisions of entries copied, for a host that anonymises or purges
 * entries itself (its own retention job, bulk SQL by batches). It runs exactly what the bundle's own erasure and
 * anonymisation run, so such a host follows future revision fields without a code change:
 *
 * - {@see self::erase()} / {@see self::eraseOwnedBy()}: the `note` and `description` values of the revisions' change sets
 *   become `{"erased": true}` (the field stays: the timeline still says that the text changed), their `reason` becomes
 *   NULL, and the entries' own `void_reason` too;
 * - {@see self::eraseReasonsBy()}: the `reason` of every revision a person made, on anyone's entry, and the
 *   `void_reason` of the entries they voided;
 * - {@see self::eraseActor()}: who made the revisions (`actor_ref` NULL, `actor_erased` true) and who voided or last
 *   corrected an entry (`voided_by`, `corrected_by` NULL).
 *
 * Each call is one unit of statements on the bundle's own entity manager (a savepoint inside a transaction the host
 * opened on that connection), in batches of at most 500 ids; nothing is flushed, and no entity manager — the host's in
 * particular — is cleared, reset or closed (rows of the bundle's manager that the call changed are detached). Ids and
 * references are compared byte for byte (a case-folding collation never reaches a look-alike's rows). Idempotent: a
 * replay changes nothing more. Public service (service id = this interface). Stateless (FrankenPHP worker mode,
 * kernel reset false).
 */
interface TimeEntryRevisionTextsEraserInterface
{
    /**
     * Erases the texts the revisions of these entries copied, and the entries' void reasons; returns the number of
     * revisions changed. Unknown ids are ignored; an empty list changes nothing.
     *
     * @param list<string> $entryIds Entry ids
     *
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the call is committed)
     */
    public function erase(array $entryIds): int;

    /**
     * {@see self::erase()} for every entry this user owns; returns the number of revisions changed. One transaction for
     * the whole owner (every owned id read first): for bulk retention, call {@see self::erase()} in your own batches.
     *
     * @param string $ownerId The owner's user id (as `TimeTrackUserRef::$id`), compared byte for byte
     *
     * @throws InvalidArgumentException When the id is empty or not an exact id (padding, invisible characters, too long)
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the call is committed)
     */
    public function eraseOwnedBy(string $ownerId): int;

    /**
     * Clears the `reason` of every revision this person made, on anyone's entry, and the `void_reason` of the entries
     * they voided; returns the number of revisions changed.
     *
     * @param string $actorRef The actor reference stored on revisions (the user id), compared byte for byte
     *
     * @throws InvalidArgumentException When the reference is empty or not an exact id
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the call is committed)
     */
    public function eraseReasonsBy(string $actorRef): int;

    /**
     * Clears this person as the actor of revisions (`actor_ref` NULL, `actor_erased` true) and as who voided or last
     * corrected an entry (`voided_by`, `corrected_by` NULL); returns the number of revisions changed. Run it after
     * {@see self::eraseReasonsBy()}, which matches revisions by that reference.
     *
     * @param string $actorRef The actor reference stored on revisions (the user id), compared byte for byte
     *
     * @throws InvalidArgumentException When the reference is empty or not an exact id
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the call is committed)
     */
    public function eraseActor(string $actorRef): int;
}
