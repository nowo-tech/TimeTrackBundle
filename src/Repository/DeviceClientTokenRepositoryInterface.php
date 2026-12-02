<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TransactionContract\TransientStorageFailure;

/**
 * Since 2.9.0 (device token exchange): a client token store that can serialise the work on one token, list and delete
 * the sessions of one device, and count the sessions of a credential. Required by the device token exchange
 * (`client_api.device_flow.exchange`) and its device cascade; the bundle's Doctrine store implements it.
 */
interface DeviceClientTokenRepositoryInterface
{
    /**
     * Runs the unit in one transaction of the bundle (a savepoint inside an open one) and returns its result.
     *
     * @template T
     *
     * @param callable(): T $unit
     *
     * @throws TransientStorageFailure When the storage failed transiently (deadlock, lock wait timeout): nothing was committed
     *
     * @return T
     */
    public function inTransaction(callable $unit): mixed;

    /**
     * The token with exactly this id, locked (`SELECT … FOR UPDATE`) and read again inside the caller's transaction;
     * null when it is gone or expired.
     */
    public function lockById(string $tokenId): ?ClientToken;

    /**
     * Locks the token row with exactly this id (`SELECT … FOR UPDATE`, expired rows included, nothing loaded into a
     * manager) inside the caller's transaction; true when the row exists. The device cascade takes it first, so it waits
     * for an exchange that holds the lock and then sees the tokens that exchange committed (audit ZHK-L1).
     */
    public function lockRowById(string $tokenId): bool;

    /**
     * The sessions issued from the credential (expired ones included), read as scalars. Never carries a token hash. The
     * token revoker's `revokeByCredential()` ends the devices of its `time` sessions first (audit ZHK-M1).
     *
     * @return list<ClientSessionRecord>
     */
    public function findSessionsByCredentialId(string $credentialId): array;

    /**
     * The sessions of one device of one owner: every token whose device key is `$deviceKey` (or whose id is, for a token
     * issued without a device key), owned by exactly `$ownerId` (byte for byte), expired ones included. Never carries a
     * token hash.
     *
     * @return list<ClientSessionRecord>
     */
    public function findDeviceSessions(string $ownerId, string $deviceKey): array;

    /**
     * {@see self::findDeviceSessions()} as a locking read (`SELECT … FOR UPDATE`, in id order) inside the caller's
     * transaction: it sees the latest committed rows whatever the snapshot of an enclosing host transaction. The device
     * cascade reads the sessions it deletes with it, after locking the time token (audit ZHP-L1).
     *
     * @return list<ClientSessionRecord>
     */
    public function lockDeviceSessions(string $ownerId, string $deviceKey): array;

    /**
     * Deletes the tokens with these ids and returns how many were deleted.
     *
     * @param list<string> $tokenIds
     */
    public function removeByIds(array $tokenIds): int;

    /**
     * How many tokens (expired ones included) were issued from the credential.
     */
    public function countByCredentialId(string $credentialId): int;
}
