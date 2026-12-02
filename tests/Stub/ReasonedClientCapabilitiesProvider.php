<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilityRefusalReasonInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use RuntimeException;

use function in_array;

/**
 * Test capabilities provider (2.9.0, device token exchange) that also says why: the families in `$allowed` are usable,
 * the families in `$featureOff` are refused as switched off, any other as not allowed; `$reason` overrides the answer
 * (e.g. an unknown string) and `$failReason` makes the reason throw.
 */
final class ReasonedClientCapabilitiesProvider implements ClientCapabilitiesProviderInterface, ClientCapabilityRefusalReasonInterface
{
    /** @var list<string> */
    public array $allowed = ['time', 'chat', 'tasks'];

    /** @var list<string> */
    public array $featureOff = [];

    public ?string $reason = null;

    public bool $failReason = false;

    public function canUse(TimeTrackUserRef $user, string $scopeFamily, ?string $context): bool
    {
        return in_array($scopeFamily, $this->allowed, true);
    }

    public function refusalReason(TimeTrackUserRef $user, string $scopeFamily): string
    {
        if ($this->failReason) {
            throw new RuntimeException('provider down');
        }

        return $this->reason ?? (in_array($scopeFamily, $this->featureOff, true) ? self::FEATURE_OFF : self::NOT_ALLOWED);
    }

    public function reset(): void
    {
        $this->allowed    = ['time', 'chat', 'tasks'];
        $this->featureOff = [];
        $this->reason     = null;
        $this->failReason = false;
    }
}
