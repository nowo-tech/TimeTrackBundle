<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Subject;

use Nowo\TimeTrackBundle\Subject\ActivityType;
use Nowo\TimeTrackBundle\Subject\ActivityTypeCatalog;
use Nowo\TimeTrackBundle\Subject\ActivityTypeList;
use Nowo\TimeTrackBundle\Subject\ActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\TimeSubjectContext;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingContextualActivityTypeProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Since 2.1.0 (Beacon spec 256): without a provider or when it fails, no activity type is accepted.
 */
final class ActivityTypeCatalogTest extends TestCase
{
    public function testWithoutProviderTheCatalogIsOff(): void
    {
        $catalog = new ActivityTypeCatalog();

        self::assertFalse($catalog->isEnabled());
        self::assertSame([], $catalog->listFor('org-a')->all());
    }

    public function testTheProviderIsAskedPerScope(): void
    {
        $provider = new class implements ActivityTypeProviderInterface {
            /** @var list<string> */
            public array $asked = [];

            /**
             * One type named after the scope.
             */
            public function activityTypesFor(string $scopeKey): ActivityTypeList
            {
                $this->asked[] = $scopeKey;

                return ActivityTypeList::of([new ActivityType('dev', 'Dev ' . $scopeKey)]);
            }
        };
        $catalog = new ActivityTypeCatalog($provider);

        self::assertTrue($catalog->isEnabled());
        self::assertSame('Dev org-a', $catalog->listFor('org-a')->find('dev')?->label);
        $catalog->listFor(null);
        self::assertSame(['org-a', ''], $provider->asked);
    }

    public function testAFailingProviderAnswersEmptyWithAWarning(): void
    {
        $logger  = new RecordingLogger();
        $catalog = new ActivityTypeCatalog(new class implements ActivityTypeProviderInterface {
            /**
             * Always fails.
             */
            public function activityTypesFor(string $scopeKey): ActivityTypeList
            {
                throw new RuntimeException('down for org-a');
            }
        }, $logger);

        self::assertSame([], $catalog->listFor('org-a')->all());
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(['bundle' => 'time_track', 'action' => 'activity_types', 'exception' => RuntimeException::class], $logger->records[0]['context']);
    }

    /** Since 2.18.0 (Beacon #810): a contextual provider gets the person and the scope asked. */
    public function testAContextualProviderGetsThePerson(): void
    {
        $provider = new RecordingContextualActivityTypeProvider();
        $catalog  = new ActivityTypeCatalog($provider);

        self::assertTrue($catalog->isEnabled());
        self::assertTrue($catalog->isContextual());
        self::assertSame('Dev 7', $catalog->listForPerson(new TestUser('7', 'ana@example.com'), 'org-a')->find('dev')?->label);
        self::assertSame('Dev 8', $catalog->listForPerson(TimeTrackUserRef::ofId(TestUser::class, '8'), null)->find('dev')?->label);
        // The context is rebuilt with the scope asked.
        $catalog->listFor('org-b', new TimeSubjectContext(TimeTrackUserRef::ofId(TestUser::class, '9'), 'org-z'));
        self::assertSame([['7', 'org-a', 'org-a'], ['8', '', ''], ['9', 'org-b', 'org-b']], $provider->asked);
    }

    /** Since 2.18.0: without a person a contextual provider is not asked and no type is accepted (deny by default). */
    public function testAContextualProviderIsNotAskedWithoutAPerson(): void
    {
        $provider = new RecordingContextualActivityTypeProvider();
        $catalog  = new ActivityTypeCatalog($provider);

        self::assertSame([], $catalog->listFor('org-a')->all());
        self::assertSame([], $provider->asked);
    }

    /** Since 2.18.0: a 2.1 provider is asked as before (the person is not passed), and the catalog is not contextual. */
    public function testALegacyProviderIsAskedWithoutThePerson(): void
    {
        $catalog = new ActivityTypeCatalog(new class implements ActivityTypeProviderInterface {
            /**
             * One type.
             */
            public function activityTypesFor(string $scopeKey): ActivityTypeList
            {
                return ActivityTypeList::of([new ActivityType('dev', 'Dev ' . $scopeKey)]);
            }
        });

        self::assertFalse($catalog->isContextual());
        self::assertSame('Dev org-a', $catalog->listForPerson(new TestUser('7', 'ana@example.com'), 'org-a')->find('dev')?->label);
    }

    /** Since 2.18.0: a failing contextual provider answers empty with the same warning. */
    public function testAFailingContextualProviderAnswersEmpty(): void
    {
        $logger  = new RecordingLogger();
        $catalog = new ActivityTypeCatalog(new class implements ContextualActivityTypeProviderInterface {
            /**
             * Always fails.
             */
            public function activityTypesFor(string $scopeKey, TimeSubjectContext $context): ActivityTypeList
            {
                throw new RuntimeException('down');
            }
        }, $logger);

        self::assertSame([], $catalog->listForPerson(new TestUser('7', 'ana@example.com'), 'org-a')->all());
        self::assertSame(RuntimeException::class, $logger->records[0]['context']['exception'] ?? null);
    }
}
