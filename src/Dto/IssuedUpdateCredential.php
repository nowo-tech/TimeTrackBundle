<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Dto;

use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;

/**
 * Since 2.12.0: a desktop update credential just issued ({@see DesktopUpdateCredentialIssuerInterface}). Show it once and
 * never log it.
 */
final readonly class IssuedUpdateCredential
{
    /**
     * @param string $credential The plain credential (`ttu_` + 43 base64url characters)
     * @param string $expiresAt Its expiry (ISO 8601)
     */
    public function __construct(
        public string $credential,
        public string $expiresAt,
    ) {
    }

    /**
     * The answer payload with the top-level `update_credential` and `update_credential_expires_at` fields added.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function addTo(array $payload): array
    {
        $payload[DesktopUpdateCredentials::FIELD]                 = $this->credential;
        $payload[DesktopUpdateCredentials::FIELD . '_expires_at'] = $this->expiresAt;

        return $payload;
    }
}
