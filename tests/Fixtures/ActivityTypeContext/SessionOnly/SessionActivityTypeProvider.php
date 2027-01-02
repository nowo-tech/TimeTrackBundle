<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\ActivityTypeContext\SessionOnly;

use Nowo\TimeTrackBundle\Subject\ActivityType;
use Nowo\TimeTrackBundle\Subject\ActivityTypeList;
use Nowo\TimeTrackBundle\Subject\ActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Since 2.18.0 (Beacon #810, the Desktop report): a 2.1 provider that reads the person from the security token, as
 * Beacon's did. On the web the firewall sets it; on the client API (Bearer, `security: false`) nobody does, so the
 * provider answers no type: the gap {@see ContextualActivityTypeProviderInterface} closes.
 */
#[Autoconfigure(public: true)]
final readonly class SessionActivityTypeProvider implements ActivityTypeProviderInterface
{
    public function __construct(private Security $security)
    {
    }

    public function activityTypesFor(string $scopeKey): ActivityTypeList
    {
        return $this->security->getUser() instanceof UserInterface
            ? ActivityTypeList::of([new ActivityType('dev', 'Development'), new ActivityType('support', 'Support', false)])
            : ActivityTypeList::empty();
    }
}
