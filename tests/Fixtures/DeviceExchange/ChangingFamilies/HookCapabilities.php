<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ChangingFamilies;

use Closure;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Since 2.13.0: allows every family but the refused ones, and plays a concurrent request once, when it is asked.
 */
#[Autoconfigure(public: true)]
final class HookCapabilities implements ClientCapabilitiesProviderInterface
{
    public ?string $refused = null;

    /** @var Closure(): void|null */
    public ?Closure $once = null;

    public function canUse(TimeTrackUserRef $user, string $scopeFamily, ?string $context): bool
    {
        $once       = $this->once;
        $this->once = null;
        if ($once instanceof Closure) {
            $once();
        }

        return $scopeFamily !== $this->refused;
    }
}
