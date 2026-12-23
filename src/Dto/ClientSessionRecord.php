<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Dto;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Enum\ClientType;

/**
 * Since 1.34.0: the fields of one stored client session the revocation by id needs (read as scalars: no entity is
 * loaded into any entity manager). Never carries the token hash.
 */
final readonly class ClientSessionRecord
{
    /**
     * @param string $id Session id (UUID, as stored)
     * @param string $ownerId Id of the session owner (the `user_id` column)
     * @param string|null $credentialId Host credential the session was issued from
     * @param ClientType $clientType Client that holds the session
     * @param string $scopeFamily Since 2.2.0: scope family of the session (`time` for every older row)
     * @param string|null $deviceKey Since 2.9.0: device key of the session (null = not read, or issued without one: the
     *                               session id then stands for its device)
     * @param list<string>|null $scopes Since 2.13.0: granted scope values as stored (null = not read, or a `time` token
     *                                  issued without a scope list)
     * @param DateTimeImmutable|null $expiresAt Since 2.13.0: expiry of the session (null = not read)
     * @param DateTimeImmutable|null $issuedAt Since 2.15.0: issue time of the session (null = not read)
     * @param DateTimeImmutable|null $lastUsedAt Since 2.15.0: last use of the session (null = never used, or not read)
     * @param DateTimeImmutable|null $originIssuedAt Since 2.15.0: when the device's session of the family began, as stored (null = at its issue, or not read)
     */
    public function __construct(
        public string $id,
        public string $ownerId,
        public ?string $credentialId,
        public ClientType $clientType,
        public string $scopeFamily = 'time',
        public ?string $deviceKey = null,
        public ?array $scopes = null,
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $issuedAt = null,
        public ?DateTimeImmutable $lastUsedAt = null,
        public ?DateTimeImmutable $originIssuedAt = null,
    ) {
    }
}
