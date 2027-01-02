<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Subject\ActivityType;
use Nowo\TimeTrackBundle\Subject\ActivityTypeList;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\TimeSubjectContext;

/**
 * Since 2.18.0 (Beacon #810): a contextual activity type provider for unit tests: one `dev` type labelled after the
 * person, and the record of every question (actor id, scope asked, scope of the context).
 */
final class RecordingContextualActivityTypeProvider implements ContextualActivityTypeProviderInterface
{
    /** @var list<array{string|null, string, string}> */
    public array $asked = [];

    public function activityTypesFor(string $scopeKey, TimeSubjectContext $context): ActivityTypeList
    {
        $this->asked[] = [$context->actor->id, $scopeKey, $context->scopeKey];

        return ActivityTypeList::of([new ActivityType('dev', 'Dev ' . $context->actor->id)]);
    }
}
