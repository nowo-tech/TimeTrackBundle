<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

/**
 * Since 2.17.0 (Beacon spec 324): host port of `GET me.season`, the seasonal scene and greetings the clients show
 * (`client_api.season.provider`). Without it `GET me` is exactly the 2.16 body.
 *
 * Asked at most once per successful `GET me` (never on `OPTIONS`, `401`, `403`, `429`, `me/capabilities` or any other
 * route, and never before sign-in). It must be cheap: in-memory rules or one PSR-6 cache entry, under 1 ms, with no
 * per-user query. It must be stateless between calls (FrankenPHP worker mode, kernel reset false): keep no per-user value
 * in its properties.
 *
 * Whatever goes wrong never fails `GET me`: an exception (the value objects throw on a bad value too) omits the key and
 * logs one warning with the exception class only; a scene URL that may not be published, or a `validUntil` beyond the
 * horizon, drops the whole season (warning with the reason, no value); an ornament URL that may not be published sends
 * `ornament: null` and keeps the season.
 */
interface ClientUserSeasonSourceInterface
{
    /**
     * The season to show the user now, or null for none.
     *
     * @param string $locale never empty: the best match of the request's `Accept-Language` (among
     *                       `framework.enabled_locales`), else `me.locale`, else `%kernel.default_locale%`
     * @param string|null $context the request's `me.context` (with `client_api.context.policy`; null otherwise), so a
     *                             season may vary per organisation
     */
    public function seasonFor(TimeTrackUserRef $user, string $locale, ?string $context): ?ClientSeason;
}
