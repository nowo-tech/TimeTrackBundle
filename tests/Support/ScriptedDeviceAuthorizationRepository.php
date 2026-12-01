<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Repository\DeviceAuthorizationRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ExpiredDeviceAuthorizationRepositoryInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use RuntimeException;

use function array_filter;
use function array_slice;
use function array_values;
use function in_array;

/**
 * Since 2.8.0 (audit ZGG): a custom device request store with scripted faults — `remove()` that does not delete
 * (`$softDelete`), an expiry listing that never runs dry (`$endless`, a new request per call from `$fabricate`), rows
 * another transaction holds (`$busy` ids) and a busy bulk delete (`$busyPurge`). Requests named `Laptop` are never
 * listed as expired (the new request of a capacity test).
 */
final class ScriptedDeviceAuthorizationRepository implements DeviceAuthorizationRepositoryInterface, ExpiredDeviceAuthorizationRepositoryInterface
{
    /** @var list<DeviceAuthorization> */
    public array $rows = [];

    public bool $softDelete = false;

    public bool $endless = false;

    /** @var list<string> */
    public array $busy = [];

    public bool $busyPurge = false;

    /** Audit ZGZ-I4: the bulk delete fails with a raw DBAL retryable exception (not through the runner). */
    public bool $busyPurgeRaw = false;

    public int $removals = 0;

    /**
     * @param Closure(): DeviceAuthorization $fabricate
     */
    public function __construct(private readonly Closure $fabricate)
    {
    }

    public function save(DeviceAuthorization $authorization): void
    {
        $this->rows[] = $authorization;
    }

    public function remove(DeviceAuthorization $authorization): void
    {
        if (in_array($authorization->getId(), $this->busy, true)) {
            throw new TransientStorageFailure(1);
        }
        ++$this->removals;
        if (!$this->softDelete) {
            $this->rows = array_values(array_filter($this->rows, static fn (DeviceAuthorization $row): bool => $row !== $authorization));
        }
    }

    public function findByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization
    {
        return null;
    }

    public function findPendingByUserCodeHash(string $userCodeHash): ?DeviceAuthorization
    {
        return null;
    }

    public function findPendingById(string $id): ?DeviceAuthorization
    {
        return null;
    }

    public function markConsumed(DeviceAuthorization $authorization): bool
    {
        return false;
    }

    public function findExpiredApproved(int $limit = 500): array
    {
        if ($this->endless) {
            return [($this->fabricate)()];
        }

        return array_slice(array_values(array_filter($this->rows, static fn (DeviceAuthorization $row): bool => $row->getClientName() !== 'Laptop')), 0, $limit);
    }

    public function purgeExpired(): int
    {
        if ($this->busyPurge) {
            throw new TransientStorageFailure(1);
        }
        if ($this->busyPurgeRaw) {
            throw new class('Lock wait timeout exceeded') extends RuntimeException implements RetryableException {
            };
        }

        return 0;
    }

    public function countUnexpired(): int
    {
        return 0;
    }
}
