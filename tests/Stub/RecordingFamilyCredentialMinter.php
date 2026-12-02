<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Client\ClientFamilyCredentialMinterInterface;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

use function count;
use function usleep;

/**
 * Test family-aware minter (2.2.0): records every request and returns `cred-<n>`. Since 2.9.0 (audit ZHK-L1)
 * `$delayMicroseconds` holds each mint that long (a slow host store inside the device token exchange's unit).
 */
final class RecordingFamilyCredentialMinter implements ClientFamilyCredentialMinterInterface
{
    /** @var list<DeviceCredentialRequest> */
    public array $requests = [];

    public int $delayMicroseconds = 0;

    public function mintForFamily(DeviceCredentialRequest $request): string
    {
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }
        $this->requests[] = $request;

        return 'cred-' . count($this->requests);
    }

    public function mintForDevice(TimeTrackUserRef $user, ClientType $clientType, string $clientName, array $scopes): string
    {
        return 'legacy-' . $clientName;
    }
}
