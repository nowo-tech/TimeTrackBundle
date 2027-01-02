<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Subject;

/**
 * Since 2.18.0 (Beacon #810): the activity types of a tenant **as seen by one person**. Optional: implement it instead of
 * {@see ActivityTypeProviderInterface} (alias this interface to your service) when the answer depends on who asks, for
 * example the organization of the person. The bundle passes the person of the request in `$context`, also on the client
 * API (Bearer tokens), where no security token of the host is set: never read the person from the security token
 * storage, the session or the request stack.
 *
 * Asked by `GET activity-types`, by the `activityTypeKey` check of `POST timer/allocate` and every other write (the
 * time's owner), by the labels of reads (the viewer) and by the web routes (the signed-in person). When the bundle has no
 * person to pass (no request context), it does not ask and no activity type is accepted (deny by default).
 *
 * A service that implements both interfaces is asked through this one. The rules of {@see ActivityTypeProviderInterface}
 * apply: never memoised by the bundle, an exception is logged (class only) and read as "no types", and the service keeps
 * no request, user or tenant data between calls (FrankenPHP worker mode, kernel reset false).
 */
interface ContextualActivityTypeProviderInterface
{
    /**
     * Every activity type of the tenant the person may use or read, retired ones included (`active: false`).
     *
     * @param string $scopeKey The tenant scope ('' = no scope)
     * @param TimeSubjectContext $context The person who asks (`actor`) and the same scope (`scopeKey`)
     */
    public function activityTypesFor(string $scopeKey, TimeSubjectContext $context): ActivityTypeList;
}
