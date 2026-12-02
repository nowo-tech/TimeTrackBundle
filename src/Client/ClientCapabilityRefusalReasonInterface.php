<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

/**
 * Since 2.9.0 (device token exchange): optional companion of {@see ClientCapabilitiesProviderInterface}. When the
 * configured `client_api.capabilities.provider` also implements it, the device token exchange asks it **why** a family
 * the provider refused at grant time ({@see ClientCapabilitiesProviderInterface::ANY_CONTEXT}) is refused, so the device
 * can tell "your organisation turned this module off" ({@see self::FEATURE_OFF}) from "you may not use it"
 * ({@see self::NOT_ALLOWED}). Without it every refusal is {@see self::NOT_ALLOWED}.
 *
 * Asked only after {@see ClientCapabilitiesProviderInterface::canUse()} answered false; it never grants anything. Any
 * other answer, or an exception (logged), is {@see self::NOT_ALLOWED}. Stateless and cheap (FrankenPHP worker mode).
 */
interface ClientCapabilityRefusalReasonInterface
{
    /** The person may not use the module (role, permission, membership). */
    public const NOT_ALLOWED = 'not_allowed';

    /** The module is switched off where the person works (an organisation or instance feature switch). */
    public const FEATURE_OFF = 'feature_off';

    /**
     * Why the person may not be granted the family now.
     *
     * @param TimeTrackUserRef $user The person
     * @param string $scopeFamily The refused family key
     *
     * @return string {@see self::NOT_ALLOWED} or {@see self::FEATURE_OFF}
     */
    public function refusalReason(TimeTrackUserRef $user, string $scopeFamily): string;
}
