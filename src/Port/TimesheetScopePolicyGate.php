<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Port;

use Nowo\TimeTrackBundle\Dto\TimeEntryView;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetContextScopeInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeActivityInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeLookupInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopePolicyInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_map;

/**
 * Asks a host {@see TimesheetScopePolicyInterface} (1.23.0) where the bundle asks its internal shape
 * {@see TimesheetScopeProviderInterface} (the 1.x interface of that name was removed in 2.0): users become references, entries {@see TimeEntryView} snapshots. Exceptions
 * propagate. Built by {@see Ports}; stateless.
 *
 * Since 2.8.0 (audit ZGZ, for other bundles that receive the gate, e.g. TaskBoard's period lock) it also implements the
 * optional extras and forwards to the policy when it implements them; otherwise it fails closed: `hasTimesheets()` is
 * true, `scope()` and `scopeForContext()` are null.
 *
 * @internal
 */
final readonly class TimesheetScopePolicyGate implements TimesheetScopeProviderInterface, TimesheetScopeActivityInterface, TimesheetScopeLookupInterface, TimesheetContextScopeInterface
{
    /**
     * Wraps the host policy.
     */
    public function __construct(private TimesheetScopePolicyInterface $policy)
    {
    }

    /**
     * Since 2.8.0: the host policy behind the gate (its optional extras, e.g. {@see TimesheetScopeActivityInterface}).
     */
    public function policy(): TimesheetScopePolicyInterface
    {
        return $this->policy;
    }

    /**
     * The policy's scopes for the user's reference.
     */
    public function scopesFor(UserInterface $user): array
    {
        return $this->policy->scopesOf(TimeTrackUserRefs::fromUser($user));
    }

    /**
     * The policy's scope for the user's reference and the task.
     */
    public function scopeKeyForTask(UserInterface $user, string $taskId, ?string $boardId): ?string
    {
        return $this->policy->scopeKeyForUserTask(TimeTrackUserRefs::fromUser($user), $taskId, $boardId);
    }

    /**
     * The policy's scopes for the snapshots of the entries.
     */
    public function scopeKeysForEntries(array $entries): array
    {
        return $this->policy->scopeKeysForEntryViews(array_map(TimeEntryView::fromEntry(...), $entries));
    }

    /**
     * Since 2.8.0: the policy's answer when it implements {@see TimesheetScopeActivityInterface}, else true (fail closed).
     */
    public function hasTimesheets(string $scopeKey): bool
    {
        return !$this->policy instanceof TimesheetScopeActivityInterface || $this->policy->hasTimesheets($scopeKey);
    }

    /**
     * Since 2.8.0: the policy's scope when it implements {@see TimesheetScopeLookupInterface}, else null.
     */
    public function scope(string $scopeKey): ?TimesheetScope
    {
        return $this->policy instanceof TimesheetScopeLookupInterface ? $this->policy->scope($scopeKey) : null;
    }

    /**
     * Since 2.8.0: the policy's scope of the context when it implements {@see TimesheetContextScopeInterface}, else null.
     */
    public function scopeForContext(TimeTrackUserRef $user, string $contextKey): ?TimesheetScope
    {
        return $this->policy instanceof TimesheetContextScopeInterface ? $this->policy->scopeForContext($user, $contextKey) : null;
    }
}
