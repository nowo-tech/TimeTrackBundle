<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\TestCase;

use function array_map;
use function count;

/**
 * Since 2.14.0 (audits ZOD-v-L2, ZPF-I4): the device sweep reads again until nothing is new, and gives up as transient
 * when a store keeps returning new sessions.
 */
final class DeviceSessionSweepTest extends TestCase
{
    public function testAStoreThatKeepsReturningNewSessionsEndsAsTransient(): void
    {
        $store = new class implements LockingDeviceClientTokenRepositoryInterface {
            public int $reads = 0;

            /** @var list<list<string>> */
            public array $removed = [];

            public function inTransaction(callable $unit): mixed
            {
                return $unit();
            }

            public function lockById(string $tokenId): ?ClientToken
            {
                return null;
            }

            public function lockRowById(string $tokenId): bool
            {
                return true;
            }

            public function findSessionsByCredentialId(string $credentialId): array
            {
                return [];
            }

            public function findDeviceSessions(string $ownerId, string $deviceKey): array
            {
                return [];
            }

            public function lockDeviceSessions(string $ownerId, string $deviceKey): array
            {
                ++$this->reads;

                return [new ClientSessionRecord('s' . $this->reads, $ownerId, null, ClientType::Desktop, 'chat', $deviceKey)];
            }

            public function removeByIds(array $tokenIds): int
            {
                $this->removed[] = $tokenIds;

                return count($tokenIds);
            }

            public function countByCredentialId(string $credentialId): int
            {
                return 0;
            }
        };

        try {
            DeviceSessionCascade::sweepDevice($store, '1', 'device', static fn (ClientSessionRecord $session): bool => true);
            self::fail('no transient failure');
        } catch (TransientStorageFailure) {
        }
        self::assertSame(DeviceSessionCascade::MAX_PASSES + 1, $store->reads);
        self::assertCount(DeviceSessionCascade::MAX_PASSES, $store->removed);

        // A session not selected, or already ended, is never deleted again.
        $store->reads = 0;
        self::assertSame([], DeviceSessionCascade::sweepDevice($store, '1', 'device', static fn (ClientSessionRecord $session): bool => false));
        self::assertSame(1, $store->reads);
        self::assertSame(['s2'], array_map(static fn (ClientSessionRecord $s): string => $s->id, DeviceSessionCascade::sweepDevice($store, '1', 'device', static fn (ClientSessionRecord $session): bool => $session->id === 's2')));
    }
}
