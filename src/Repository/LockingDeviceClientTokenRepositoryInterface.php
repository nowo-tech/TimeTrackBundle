<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;

/**
 * Since 2.10.0 (audit ZHP-L1): optional store capability on top of {@see DeviceClientTokenRepositoryInterface} — the
 * sessions of one device read with a write lock inside the caller's transaction. The device cascade
 * ({@see DeviceSessionCascade}) uses it after it locked the time token's row: on InnoDB (MySQL / MariaDB REPEATABLE READ,
 * MariaDB `innodb_snapshot_isolation=OFF`) and on PostgreSQL READ COMMITTED a locking read sees the latest committed
 * rows whatever the caller's snapshot, so a revocation called inside a host transaction that already read still ends
 * the family tokens an exchange committed. Two residuals (audit ZHT-1): in a PostgreSQL REPEATABLE READ / SERIALIZABLE
 * host transaction `FOR UPDATE` cannot see rows committed after the snapshot, so such a token may be missed; on MariaDB
 * 11.6.2+ with `innodb_snapshot_isolation=ON` the locking read fails with error 1020 and the call throws
 * {@see TransientStorageFailure} (fail-closed: retry the whole transaction). A store without it is read with {@see DeviceClientTokenRepositoryInterface::findDeviceSessions()} instead
 * (no row lock; the 2.9.0 behaviour). The Doctrine store implements it.
 */
interface LockingDeviceClientTokenRepositoryInterface extends DeviceClientTokenRepositoryInterface
{
    /**
     * The sessions of {@see DeviceClientTokenRepositoryInterface::findDeviceSessions()} — every token of `$ownerId`
     * (byte for byte) whose device key is `$deviceKey`, or whose id is (a token issued without a device key), expired
     * ones included — locked (`SELECT … FOR UPDATE`) inside the caller's transaction. Only that device's rows may be
     * locked (an index on the device key and the owner), never every token of the owner. Never carries a token hash.
     *
     * @return list<ClientSessionRecord>
     */
    public function lockDeviceSessions(string $ownerId, string $deviceKey): array;
}
