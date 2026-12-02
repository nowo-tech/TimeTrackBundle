<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;

/**
 * Since 2.10.1 (audit ZHS-1): optional store capability on top of {@see DeviceClientTokenRepositoryInterface} — the
 * sessions of one credential read with a write lock inside the caller's transaction. The token revoker's
 * {@see ClientTokenRevoker::revokeByCredential()} uses it to find the credential's `time` sessions before it ends their
 * devices: a locking read sees the latest committed rows on InnoDB and PostgreSQL whatever the caller's snapshot, so a
 * revocation called inside a host transaction that already read (MySQL / MariaDB REPEATABLE READ) still finds a time
 * session issued after that snapshot and ends its device's family tokens. A store without it is read with
 * {@see DeviceClientTokenRepositoryInterface::findSessionsByCredentialId()} instead (no row lock; the 2.10.0 behaviour).
 * The Doctrine store implements it.
 *
 * A separate interface (not a new method of {@see LockingDeviceClientTokenRepositoryInterface}) so that a custom store
 * written against 2.10.0 keeps working unchanged in a patch release.
 */
interface LockingCredentialClientTokenRepositoryInterface extends DeviceClientTokenRepositoryInterface
{
    /**
     * The sessions of {@see DeviceClientTokenRepositoryInterface::findSessionsByCredentialId()} — every token issued from
     * `$credentialId` (byte for byte), expired ones included, in id order — locked (`SELECT … FOR UPDATE`) inside the
     * caller's transaction. Only that credential's rows may be locked (an index on the credential id), never the table.
     * Never carries a token hash.
     *
     * @return list<ClientSessionRecord>
     */
    public function lockSessionsByCredentialId(string $credentialId): array;
}
