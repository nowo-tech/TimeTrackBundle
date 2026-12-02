<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientFamilyCredentialMinterInterface;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\OrphanedCredentialRevokerInterface;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use RuntimeException;

use function count;

/**
 * Test family minter of the device token exchange (2.9.0): records every request, numbers the credentials, records the
 * revocations; `$failFamily` makes minting that family throw (after the earlier families of the call were minted; an
 * InvalidArgumentException with `$failInvalid`, audit ZHK-L2) and `$failRevoke` makes every revocation throw.
 */
final class ExchangeCredentialMinter implements ClientFamilyCredentialMinterInterface, OrphanedCredentialRevokerInterface
{
    /** @var list<DeviceCredentialRequest> */
    public array $requests = [];

    /** @var list<array{0: string, 1: string}> */
    public array $revoked = [];

    public ?string $failFamily = null;

    public bool $failRevoke = false;

    public bool $failInvalid = false;

    public function mintForFamily(DeviceCredentialRequest $request): string
    {
        if ($request->scopeFamily === $this->failFamily) {
            throw $this->failInvalid ? new InvalidArgumentException('host detail: shard 7 rejected the label') : new RuntimeException('host store down');
        }
        $this->requests[] = $request;

        return 'xcred-' . count($this->requests);
    }

    public function mintForDevice(TimeTrackUserRef $user, ClientType $clientType, string $clientName, array $scopes): string
    {
        return 'xlegacy-' . $clientName;
    }

    public function revokeOrphanedCredential(string $credentialId, string $scopeFamily): void
    {
        if ($this->failRevoke) {
            throw new RuntimeException('host revoke down');
        }
        $this->revoked[] = [$credentialId, $scopeFamily];
    }

    public function reset(): void
    {
        $this->requests    = [];
        $this->revoked     = [];
        $this->failFamily  = null;
        $this->failRevoke  = false;
        $this->failInvalid = false;
    }
}
