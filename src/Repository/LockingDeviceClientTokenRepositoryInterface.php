<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;

/**
 * Since 2.10.0 (audit ZHP-L1): optional store capability on top of {@see DeviceClientTokenRepositoryInterface} — the
 * sessions of one device read with a write lock inside the caller's transaction. The device cascade
 * ({@see DeviceSessionCascade}) uses it after it locked the time token's row: a locking
 * read sees the latest committed rows on InnoDB and PostgreSQL whatever the caller's snapshot, so a revocation called
 * inside a host transaction that already read (MySQL / MariaDB REPEATABLE READ) still ends the family tokens an exchange
 * committed. A store without it is read with {@see DeviceClientTokenRepositoryInterface::findDeviceSessions()} instead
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
