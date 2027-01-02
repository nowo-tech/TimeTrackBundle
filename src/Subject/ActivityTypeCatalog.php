<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Subject;

use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Since 2.1.0 (Beacon spec 256): the configured {@see ActivityTypeProviderInterface} (none = activity types off), asked
 * deny by default: a provider exception (also a list it built with more than 500 types or a duplicate key) is logged with
 * its class only and read as an empty list. Never memoised (worker mode).
 *
 * Since 2.18.0 (Beacon #810) the provider may be a {@see ContextualActivityTypeProviderInterface}: it is then asked with
 * the person of the call ({@see TimeSubjectContext}), and a call without a person gets no type (deny by default). A
 * provider of the 2.1 interface is asked as before, without the person.
 *
 * @internal
 */
final readonly class ActivityTypeCatalog
{
    private LoggerInterface $logger;

    /**
     * Receives the configured provider, or null.
     */
    public function __construct(private ActivityTypeProviderInterface|ContextualActivityTypeProviderInterface|null $provider = null, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Whether an activity type provider is configured.
     */
    public function isEnabled(): bool
    {
        return $this->provider !== null;
    }

    /**
     * Since 2.18.0: whether the provider answers per person ({@see ContextualActivityTypeProviderInterface}).
     */
    public function isContextual(): bool
    {
        return $this->provider instanceof ContextualActivityTypeProviderInterface;
    }

    /**
     * The tenant's activity types (empty without a provider or when it fails).
     *
     * @param string|null $scopeKey The tenant scope (null = none, asked as '')
     * @param TimeSubjectContext|null $context Since 2.18.0: the person who asks (null = none: a contextual provider is not asked and the list is empty)
     */
    public function listFor(?string $scopeKey, ?TimeSubjectContext $context = null): ActivityTypeList
    {
        $provider = $this->provider;
        if ($provider === null || ($provider instanceof ContextualActivityTypeProviderInterface && !$context instanceof TimeSubjectContext)) {
            return ActivityTypeList::empty();
        }

        try {
            return $provider instanceof ContextualActivityTypeProviderInterface && $context instanceof TimeSubjectContext
                // The context carries the scope asked, so a provider never sees two different scopes in one call.
                ? $provider->activityTypesFor($scopeKey ?? '', new TimeSubjectContext($context->actor, $scopeKey ?? ''))
                : $this->legacy($provider, $scopeKey ?? '');
        } catch (Throwable $exception) {
            // REQ-OBS-001: the exception class only.
            $this->logger->warning('TimeTrack activity type provider failed; no activity type is accepted.', ['bundle' => 'time_track', 'action' => 'activity_types', 'exception' => $exception::class]);

            return ActivityTypeList::empty();
        }
    }

    /**
     * Since 2.18.0: the tenant's activity types as seen by this person ({@see self::listFor()} with their context).
     *
     * @param object $person The security user, or a framework-free {@see TimeTrackUserRef}, who asks
     * @param string|null $scopeKey The tenant scope (null = none, asked as '')
     */
    public function listForPerson(object $person, ?string $scopeKey): ActivityTypeList
    {
        $actor = $person instanceof TimeTrackUserRef ? $person : TimeTrackUserRefs::fromUser($person);

        return $this->listFor($scopeKey, new TimeSubjectContext($actor, $scopeKey ?? ''));
    }

    /**
     * The 2.1 provider, asked without the person.
     */
    private function legacy(ActivityTypeProviderInterface|ContextualActivityTypeProviderInterface $provider, string $scopeKey): ActivityTypeList
    {
        /* @var ActivityTypeProviderInterface $provider a contextual provider never gets here */
        return $provider->activityTypesFor($scopeKey);
    }
}
