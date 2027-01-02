<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\ActivityTypeContext\Contextual;

use Nowo\TimeTrackBundle\Subject\ActivityType;
use Nowo\TimeTrackBundle\Subject\ActivityTypeList;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\TimeSubjectContext;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

use function in_array;

/**
 * Since 2.18.0 (Beacon #810): a host provider that answers per person, like an organization's types: the people in
 * `$members` get `dev` and `support` (and the retired `legacy`), anybody else none. Keeps only the record of what it was
 * asked, reset by the test (no request data between calls).
 */
#[Autoconfigure(public: true)]
final class PersonActivityTypeProvider implements ContextualActivityTypeProviderInterface
{
    /** @var list<string> user ids */
    public array $members = [];

    /** @var list<array{string|null, string, string}> actor id, scope asked, scope of the context */
    public array $asked = [];

    public function activityTypesFor(string $scopeKey, TimeSubjectContext $context): ActivityTypeList
    {
        $this->asked[] = [$context->actor->id, $scopeKey, $context->scopeKey];

        return in_array((string) $context->actor->id, $this->members, true)
            ? ActivityTypeList::of([new ActivityType('dev', 'Development'), new ActivityType('support', 'Support', false), new ActivityType('legacy', 'Legacy', true, false)])
            : ActivityTypeList::empty();
    }

    public function reset(): void
    {
        $this->members = [];
        $this->asked   = [];
    }
}
