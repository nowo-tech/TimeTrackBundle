<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ChangingFamilies;

use Closure;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Since 2.13.0: a host whose `vault` family changes its exchange setting while the application runs.
 */
#[Autoconfigure(public: true)]
final class ChangingScopeFamilies implements DeviceScopeFamilyProviderInterface
{
    public DeviceFamilyExchange $vault = DeviceFamilyExchange::Denied;

    /** Since 2.13.1: runs before each read of the families (a test changes the setting at a chosen moment). */
    public ?Closure $onRead = null;

    public function scopeFamilies(): iterable
    {
        if ($this->onRead instanceof Closure) {
            ($this->onRead)();
        }
        yield new DeviceScopeFamily('chat', 'Chat', ['chat:read' => 'Read your conversations']);
        yield new DeviceScopeFamily('vault', 'Vault', ['vault:list' => 'List your items', 'vault:reveal' => 'Reveal a value'], $this->vault, $this->vault === DeviceFamilyExchange::Limited ? ['vault:list'] : []);
    }
}
