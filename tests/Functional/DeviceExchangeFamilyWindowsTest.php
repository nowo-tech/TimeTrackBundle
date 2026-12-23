<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;

use function array_map;
use function array_values;

/**
 * Since 2.15.0 (audit ZPH-1, owner decision): with the device token exchange allowed for a family that sets its own
 * windows, the windows hold for the device: a minted token inherits the start of the device's session of the family
 * (the cap counts from the time token's start, or from the approval) and the device's last use of the family (the idle
 * window counts from it). Past them the exchange answers `approval_required`, keeps the device's tokens of the family,
 * and a second exchange cannot start the windows again. Runs on SQLite and, in CI, on MySQL, MariaDB and PostgreSQL.
 */
final class DeviceExchangeFamilyWindowsTest extends FunctionalTestCase
{
    private MockClock $clock;

    protected static function timeTrackConfig(): array
    {
        return [
            'clients'    => ['session_sliding' => true],
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true, 'rate_limit' => 100, 'replay_window_seconds' => 1],
                    'scope_families' => [
                        'notes' => ['label' => 'Notes', 'scopes' => ['notes:read' => 'Read your notes'], 'session_idle_ttl' => 604_800, 'session_absolute_ttl' => 2_592_000],
                        'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']],
                    ],
                ],
                'credential_issuer' => ExchangeCredentialMinter::class,
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->minter()->reset();
        /** @var CacheItemPoolInterface $pool */
        $pool        = self::getContainer()->get('cache.time_track_test');
        $this->clock = new MockClock('2026-12-23 10:00:01 UTC');
        self::getContainer()->set(ClientApiRateLimiter::class, new ClientApiRateLimiter($pool, $this->clock));
    }

    public function testRepeatedExchangesPastTheCapAreRefused(): void
    {
        $time = $this->login();
        self::assertArrayHasKey('accessToken', $this->exchange($time, 'notes'));
        $notes = $this->rows('notes')[0];

        // The device signed in 31 days ago: the notes cap (30 days) counts from that sign-in.
        $this->shift($this->rows('time')[0]->getId(), '-31 days', null);
        $this->shift($notes->getId(), '-31 days', '-1 hour');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->plainOf('notes'));
        self::assertResponseStatusCodeSame(401);

        foreach ([1, 2] as $attempt) {
            self::assertSame(['family' => 'notes', 'refused' => 'approval_required'], $this->exchange($time, 'notes'), 'attempt ' . $attempt);
            self::assertSame([$notes->getId()], array_map(static fn (ClientToken $t): string => $t->getId(), $this->rows('notes')), 'the device\'s token of the family is kept');
        }
        self::assertCount(1, $this->minter()->requests, 'nothing minted after the first exchange');

        // Without any token of the family left (purged), the cap still counts from the time token's start.
        $this->bundleEntityManager()->getConnection()->executeStatement('DELETE FROM time_track_client_tokens WHERE id = ?', [$notes->getId()]);
        self::assertSame(['family' => 'notes', 'refused' => 'approval_required'], $this->exchange($time, 'notes'));
        self::assertArrayHasKey('accessToken', $this->exchange($time, 'chat'), 'a family without windows is given as before');
    }

    public function testTheIdleWindowCountsFromTheDevicesLastUse(): void
    {
        $time = $this->login();
        $this->exchange($time, 'notes');
        $first = $this->rows('notes')[0];
        $this->shift($this->rows('time')[0]->getId(), '-10 days', null);
        $this->shift($first->getId(), '-10 days', '-6 days');

        $answer = $this->exchange($time, 'notes');
        self::assertArrayHasKey('accessToken', $answer);
        $rows = $this->rows('notes');
        self::assertCount(1, $rows, 'the previous token was rotated');
        $second = $rows[0];
        self::assertNotSame($first->getId(), $second->getId());
        self::assertSame($this->at('-10 days'), $second->getSessionOriginAt()->format('Y-m-d H:i'), 'the start of the device\'s session');
        self::assertSame($this->at('-6 days'), $second->getLastUsedAt()?->format('Y-m-d H:i'), 'the device\'s last use of the family');
        self::assertSame($this->at('+1 day'), $second->getExpiresAt()->format('Y-m-d H:i'), 'idle from the last use, not from the mint');

        $this->shift($second->getId(), null, '-8 days');
        self::assertSame(['family' => 'notes', 'refused' => 'approval_required'], $this->exchange($time, 'notes'));
        self::assertSame([$second->getId()], array_map(static fn (ClientToken $t): string => $t->getId(), $this->rows('notes')));
    }

    /**
     * @return array<string, mixed>
     */
    private function exchange(string $time, string $family): array
    {
        $this->clock->modify('+10 seconds');
        $body = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => [$family]], $time);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsList($body['families'] ?? null);
        self::assertIsArray($body['families'][0] ?? null);
        if (isset($body['families'][0]['accessToken'])) {
            $this->plain[$family] = (string) $body['families'][0]['accessToken'];
        }

        return $body['families'][0];
    }

    /** @var array<string, string> */
    private array $plain = [];

    private function plainOf(string $family): string
    {
        return $this->plain[$family] ?? '';
    }

    private function shift(string $id, ?string $issued, ?string $lastUsed): void
    {
        $connection = $this->bundleEntityManager()->getConnection();
        if ($issued !== null) {
            // The row as if issued then (no carried start of its own).
            $connection->executeStatement('UPDATE time_track_client_tokens SET created_at = ?, origin_issued_at = NULL WHERE id = ?', [$this->stamp($issued), $id]);
        }
        if ($lastUsed !== null) {
            $connection->executeStatement('UPDATE time_track_client_tokens SET last_used_at = ? WHERE id = ?', [$this->stamp($lastUsed), $id]);
        }
        $this->clearEntityManagers();
    }

    private function stamp(string $offset): string
    {
        return (new DateTimeImmutable($offset))->format('Y-m-d H:i:s');
    }

    private function at(string $offset): string
    {
        return (new DateTimeImmutable($offset))->format('Y-m-d H:i');
    }

    /**
     * @return list<ClientToken>
     */
    private function rows(string $family): array
    {
        $this->clearEntityManagers();

        return array_values($this->bundleEntityManager()->getRepository(ClientToken::class)->findBy(['scopeFamily' => $family], ['createdAt' => 'ASC']));
    }

    private function minter(): ExchangeCredentialMinter
    {
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);

        return $minter;
    }
}
