<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ScopeVisibility;

use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;

/**
 * Since 2.16.0: a chat family with a scope only support agents may hold.
 */
final class SupportScopeFamilies implements DeviceScopeFamilyProviderInterface
{
    public function scopeFamilies(): iterable
    {
        yield new DeviceScopeFamily('chat', 'Chat', ['chat:read' => 'Read your conversations', 'chat:support' => 'Answer support tickets']);
    }
}
