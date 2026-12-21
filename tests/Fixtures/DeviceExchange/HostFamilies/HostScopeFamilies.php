<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\HostFamilies;

use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;

/**
 * Since 2.13.0: a host's own families, one per exchange setting (`chat` is written as before 2.13).
 */
final class HostScopeFamilies implements DeviceScopeFamilyProviderInterface
{
    public function scopeFamilies(): iterable
    {
        yield new DeviceScopeFamily('chat', 'Chat', ['chat:read' => 'Read your conversations', 'chat:write' => 'Send messages']);
        yield new DeviceScopeFamily('files', 'Files', ['files:read' => 'Open your files'], DeviceFamilyExchange::Denied);
        yield new DeviceScopeFamily('wiki', 'Wiki', ['wiki:read' => 'Read the wiki', 'wiki:write' => 'Edit the wiki'], DeviceFamilyExchange::Limited, ['wiki:read']);
    }
}
