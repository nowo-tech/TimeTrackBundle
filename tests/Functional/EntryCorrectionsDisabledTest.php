<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;

use function str_repeat;

/**
 * Since 2.5.0 (audit ZEL-TT-L2): with `client_api.corrections.enabled: false` the correction branch of PATCH
 * entries/{id} answers 404 (nothing written); the billable branch and void are unchanged.
 */
final class EntryCorrectionsDisabledTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['manual_entries' => ['enabled' => true], 'client_api' => ['corrections' => ['enabled' => false]]];
    }

    public function testCorrectionsAnswer404AndBillableStillWorks(): void
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $start = (new DateTimeImmutable('today -1 day'))->setTime(9, 0);
        $entry = new TimeEntry($user, 'task-1', 'Task', null, $start, $start->modify('+10 minutes'), 600, TimeEntrySource::Desktop);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::EntriesWrite])['token'];

        self::assertSame('not_found', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => str_repeat('a', 64), 'note' => 'x'], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['billable' => true], $token)['entry']['billable'] ?? null);
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'), 'only the void');
    }
}
