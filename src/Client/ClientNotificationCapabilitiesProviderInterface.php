<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

/**
 * Since 2.5.1 (Beacon spec 267 C-1): host port that supplies the `notifications` fields of `GET me/capabilities` — the
 * most a notification preview of each module may show for the person in the request's context (an organization
 * maximum, for example). Configure it with `client_api.capabilities.notifications_provider` (a service id).
 *
 * The bundle asks it once per `GET me/capabilities` request, with the modules (`chat`, `tasks`) that are usable in that
 * request ({@see ClientCapabilitiesResolver::capabilitiesOf()}); a module that is not usable is never asked for and its
 * key is absent from the answer. The fields are informative only (clients grey out levels): the preview endpoints of
 * each module must clamp to the same maximum on the server.
 *
 * Answer per module:
 *
 * - {@see self::NONE}, {@see self::SENDER} or {@see self::TEXT} — the maximum level (ordered `none` < `sender` < `text`);
 * - `null` — no maximum: the field is `"text"`.
 *
 * A module missing from the answer, an unknown value or an exception is reported as {@see self::NONE} (fail closed; an
 * exception is logged). Without a provider the response has no `notifications` key (2.5.0 shape).
 *
 * Must be read-only and cheap (one read per request, no per-object query); keep no request, user or tenant data in the
 * service between calls (FrankenPHP worker mode, kernel reset false).
 */
interface ClientNotificationCapabilitiesProviderInterface
{
    /** No preview: a generic text only. */
    public const NONE = 'none';

    /** The actor (and, where the module allows it, the place), no content. */
    public const SENDER = 'sender';

    /** Sender plus a short excerpt of the content. */
    public const TEXT = 'text';

    /**
     * The modules that may carry `notifications` fields, in response order.
     *
     * @var list<string>
     */
    public const MODULES = ['chat', 'tasks'];

    /**
     * The preview maximum of each usable module for the person in the request's context.
     *
     * @param TimeTrackUserRef $user The token's person
     * @param string|null $context The context the modules were evaluated in (the `context` of the response; null without a context policy)
     * @param list<string> $modules The usable modules among {@see self::MODULES} (never empty)
     *
     * @return array<string, string|null> Module => {@see self::NONE} | {@see self::SENDER} | {@see self::TEXT} | null (no maximum = text)
     */
    public function previewMaximumsOf(TimeTrackUserRef $user, ?string $context, array $modules): array;
}
