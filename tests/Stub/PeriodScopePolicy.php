<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Timesheet\TimesheetContextScopeInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeActivityInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeLookupInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopePolicyInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use RuntimeException;

use function array_map;
use function in_array;

/**
 * Since 2.8.0: a host scope policy with every optional extra (lookup by key, activity, context map). `$memberships[userId]`
 * lists the user's scope keys; `$scopes[key]` the scopes (with their periods); `$active` the keys that keep timesheets;
 * `$contexts[contextKey]` the scope key of a client context. A key in `$failing` makes the extras throw.
 */
final class PeriodScopePolicy implements TimesheetScopePolicyInterface, TimesheetScopeLookupInterface, TimesheetScopeActivityInterface, TimesheetContextScopeInterface
{
    /**
     * @param array<int|string, list<string>> $memberships
     * @param array<string, TimesheetScope> $scopes
     * @param list<string> $active
     * @param array<string, string> $contexts
     * @param list<string> $failing
     */
    public function __construct(
        public array $memberships = [],
        public array $scopes = [],
        public array $active = [],
        public array $contexts = [],
        public array $failing = [],
    ) {
    }

    public function scopesOf(TimeTrackUserRef $user): array
    {
        return array_map(fn (string $key): TimesheetScope => $this->scopes[$key] ?? new TimesheetScope($key, 'Org ' . $key), $this->memberships[$user->id] ?? []);
    }

    public function scopeKeyForUserTask(TimeTrackUserRef $user, string $taskId, ?string $boardId): ?string
    {
        return $this->memberships[$user->id][0] ?? null;
    }

    public function scopeKeysForEntryViews(array $entries): array
    {
        return [];
    }

    public function scope(string $scopeKey): ?TimesheetScope
    {
        return $this->scopes[$scopeKey] ?? null;
    }

    public function hasTimesheets(string $scopeKey): bool
    {
        if (in_array($scopeKey, $this->failing, true)) {
            throw new RuntimeException('activity store down');
        }

        return in_array($scopeKey, $this->active, true);
    }

    public function scopeForContext(TimeTrackUserRef $user, string $contextKey): ?TimesheetScope
    {
        if (in_array($contextKey, $this->failing, true)) {
            throw new RuntimeException('context store down');
        }
        $key = $this->contexts[$contextKey] ?? null;

        return $key === null ? null : ($this->scopes[$key] ?? new TimesheetScope($key, 'Org ' . $key));
    }
}
