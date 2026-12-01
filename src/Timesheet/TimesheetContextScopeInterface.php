<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

use Nowo\TimeTrackBundle\Client\ClientContextPolicyInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

/**
 * Since 2.8.0 (TT-3): optional extra of a {@see TimesheetScopePolicyInterface} service (`timesheets.scope_provider`).
 * With a client API context policy (`client_api.context.policy`, {@see ClientContextPolicyInterface}), the timesheet
 * routes (`GET timesheets`, `submit`, `withdraw`, `GET me.timesheet`) use the scope this method maps the request's
 * context to, instead of the user's first scope; a `scope` the client names that is not that scope answers 404.
 *
 * The scope must be one of the user's ({@see TimesheetScopePolicyInterface::scopesOf()}; the access guard checks it
 * again). Read-only, cheap and stateless between calls (FrankenPHP worker mode, kernel reset false).
 */
interface TimesheetContextScopeInterface
{
    /**
     * The user's scope of the context (the key the context policy allowed for the request), or null (404).
     */
    public function scopeForContext(TimeTrackUserRef $user, string $contextKey): ?TimesheetScope;
}
