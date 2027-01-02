<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Entity;

use App\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Client\IdentityScopePolicy;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\ValueObject\Uuid;

use function array_filter;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function preg_match;
use function reset;

/**
 * Device authorization request of the device flow (RFC 8628 shape). Device code and user code are stored as SHA-256
 * hashes only; the request is single use (approved → consumed on the first token exchange) and expires after
 * `client_api.device_flow.code_ttl`.
 *
 * Since 2.2.0 a request names one scope family ({@see DeviceScopeFamily}) and may carry the device key of a token the
 * device already holds (proven with its Bearer token), so the new token joins that device's row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'time_track_device_codes')]
#[ORM\Index(name: 'time_track_device_codes_user_code_idx', columns: ['user_code_hash'])]
#[ORM\Index(name: 'time_track_device_codes_expires_idx', columns: ['expires_at'])]
class DeviceAuthorization
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 16, enumType: DeviceAuthorizationStatus::class)]
    private DeviceAuthorizationStatus $status = DeviceAuthorizationStatus::Pending;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?object $user = null;

    #[ORM\Column(name: 'credential_id', type: 'string', length: 191, nullable: true)]
    private ?string $credentialId = null;

    #[ORM\Column(name: 'last_polled_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $lastPolledAt = null;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $scopes;

    /**
     * Since 2.19.0 (Beacon #160): how the person who approved the request signed in ({@see SignInMethods}), copied to every
     * session the request issues; null = not approved yet, or approved before 2.19.0.
     */
    #[ORM\Column(name: 'sign_in_method', type: 'string', length: 32, nullable: true)]
    private ?string $signInMethod = null;

    /**
     * Since 2.7.0 (Beacon Desktop Q-BD-6 option B): the families one approval offers when the device asked for more than
     * one, in the order asked (the first is `scope_family` / `scopes`), each with its own state and credential; null =
     * a single-family request (every request before 2.7).
     *
     * @var list<array{family: string, scopes: list<string>, state: string, credentialId: string|null}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $families = null;

    /** Since 2.7.0: a family the user has not decided yet. */
    public const FAMILY_PENDING = 'pending';

    /** Since 2.7.0: a ticked family whose token was not fetched yet. */
    public const FAMILY_APPROVED = 'approved';

    /** Since 2.7.0: an unticked or refused family the device was not told about yet. */
    public const FAMILY_DENIED = 'denied';

    /** Since 2.7.0: a family whose token was fetched (never again: no replay). */
    public const FAMILY_ISSUED = 'issued';

    /** Since 2.7.0: a denied family the device was told about (`access_denied`). */
    public const FAMILY_CLOSED = 'closed';

    /**
     * Creates a pending request.
     *
     * @param list<ClientScope|string> $scopes Requested scopes (since 2.2.0 the scope values of `$scopeFamily`)
     * @param string|null $ipPrefix IPv4 /24 or IPv6 /64 of the requesting device (shown on the approval page)
     * @param string $scopeFamily Since 2.2.0: the requested scope family (default `time`)
     * @param string|null $deviceKey Since 2.2.0: the device key the issued token gets
     * @param string|null $linkOwnerId Since 2.2.0: the user id of the token the device presented (null = none)
     */
    public function __construct(
        #[ORM\Column(name: 'device_code_hash', type: 'string', length: 64, unique: true)]
        private string $deviceCodeHash,
        #[ORM\Column(name: 'user_code_hash', type: 'string', length: 64)]
        private string $userCodeHash,
        #[ORM\Column(name: 'client_type', type: 'string', length: 16, enumType: ClientType::class)]
        private ClientType $clientType,
        #[ORM\Column(name: 'client_name', type: 'string', length: 100)]
        private string $clientName,
        array $scopes,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        private DateTimeImmutable $expiresAt,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'ip_prefix', type: 'string', length: 64, nullable: true)]
        private ?string $ipPrefix = null,
        #[ORM\Column(name: 'scope_family', type: 'string', length: 32, options: ['default' => 'time'])]
        private string $scopeFamily = DeviceScopeFamily::TIME,
        #[ORM\Column(name: 'device_key', type: 'string', length: 36, nullable: true)]
        private ?string $deviceKey = null,
        // Since 2.2.0 (audit ZBV-M1): only this user may approve; compared in PHP (===), never in SQL.
        #[ORM\Column(name: 'link_owner_id', type: 'string', length: 191, nullable: true)]
        private ?string $linkOwnerId = null,
    ) {
        $this->id     = Uuid::generate()->toString();
        $this->scopes = $this->scopeFamily === DeviceScopeFamily::TIME
            ? ClientScope::values(ClientScope::normalize($scopes))
            : array_values(array_unique(array_filter($scopes, static fn (mixed $scope): bool => is_string($scope) && preg_match(DeviceScopeFamily::SCOPE_PATTERN, $scope) === 1)));
    }

    /**
     * Since 2.7.0: offers several families in one request (the first must be the request's own family; fewer than two
     * keeps the single-family request).
     *
     * @param list<DeviceScopeRequest> $families
     */
    public function offerFamilies(array $families): void
    {
        if (count($families) < 2 || $families[0]->family !== $this->scopeFamily) {
            return;
        }
        $offered = [];
        foreach ($families as $index => $family) {
            $offered[] = ['family' => $family->family, 'scopes' => $index === 0 ? $this->getScopeValues() : $family->scopes, 'state' => self::FAMILY_PENDING, 'credentialId' => null];
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->families = $offered;
    }

    /**
     * Since 2.16.0: keeps of an offered family only the scopes given (the ones the person may hold,
     * {@see ClientScopeVisibilityInterface}), in the order asked. Never adds a scope.
     *
     * @param list<string> $visible
     */
    public function narrowScopes(string $family, array $visible): void
    {
        $keep = static fn (array $scopes): array => array_values(array_filter($scopes, static fn (string $scope): bool => in_array($scope, $visible, true)));
        if ($family === $this->scopeFamily) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->scopes = $keep($this->scopes);
        }
        if ($this->families === null) {
            return;
        }
        $families = $this->families;
        foreach ($families as $index => $entry) {
            if ($entry['family'] === $family) {
                $families[$index]['scopes'] = $keep($entry['scopes']);
            }
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->families = $families;
    }

    /**
     * Since 2.18.0 (Beacon #797): replaces the scopes of an offered family with the identity scope alone (a desktop whose
     * person may only be identified: {@see IdentityScopePolicy}). The only change that is
     * not a narrowing: the service calls it for the `time` family and `identity:read` only.
     */
    public function narrowToIdentity(string $family, string $identityScope): void
    {
        if ($family === $this->scopeFamily) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->scopes = [$identityScope];
        }
        if ($this->families === null) {
            return;
        }
        $families = $this->families;
        foreach ($families as $index => $entry) {
            if ($entry['family'] === $family) {
                $families[$index]['scopes'] = [$identityScope];
            }
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->families = $families;
    }

    /** Since 2.7.0: whether the request offers several families. */
    public function isMultiFamily(): bool
    {
        return $this->families !== null;
    }

    /**
     * Since 2.7.0: the offered families with their scopes, the request's own family first (one entry for a
     * single-family request).
     *
     * @return list<DeviceScopeRequest>
     */
    public function getOfferedFamilies(): array
    {
        if ($this->families === null) {
            return [new DeviceScopeRequest($this->scopeFamily, $this->getScopeValues())];
        }
        $offered = [];
        foreach ($this->families as $family) {
            $offered[] = new DeviceScopeRequest($family['family'], $family['scopes']);
        }

        return $offered;
    }

    /**
     * Since 2.7.0: the state of an offered family of a multi-family request (null when not offered or single-family).
     */
    public function getFamilyState(string $family): ?string
    {
        foreach ($this->families ?? [] as $entry) {
            if ($entry['family'] === $family) {
                return $entry['state'];
            }
        }

        return null;
    }

    /**
     * Since 2.7.0: the credential the host minted for a family (the request's credential for a single-family request).
     */
    public function getFamilyCredentialId(string $family): ?string
    {
        if ($this->families === null) {
            return $family === $this->scopeFamily ? $this->credentialId : null;
        }
        foreach ($this->families as $entry) {
            if ($entry['family'] === $family) {
                return $entry['credentialId'];
            }
        }

        return null;
    }

    /**
     * Since 2.7.0: approves the ticked families of a multi-family request with the credentials the host minted (family
     * => credential id); every other offered family is denied. The request's credential is the first minted one.
     *
     * @param non-empty-array<string, string> $credentials
     * @param string|null $signInMethod Since 2.19.0: how the person signed in ({@see SignInMethods}; checked by the caller; null = not recorded)
     */
    public function approveFamilies(object $user, array $credentials, string $deviceKey, ?string $signInMethod = null): void
    {
        $families = $this->families ?? [];
        foreach ($families as $index => $entry) {
            $credential                       = $credentials[$entry['family']] ?? null;
            $families[$index]['state']        = $credential !== null ? self::FAMILY_APPROVED : self::FAMILY_DENIED;
            $families[$index]['credentialId'] = $credential;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->families = $families;
        $this->approve($user, reset($credentials), $deviceKey, $signInMethod);
    }

    /**
     * Since 2.7.0: moves an offered family of a multi-family request to a new state.
     */
    public function markFamily(string $family, string $state): void
    {
        $families = $this->families ?? [];
        foreach ($families as $index => $entry) {
            if ($entry['family'] === $family) {
                $families[$index]['state'] = $state;
            }
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->families = $families;
    }

    /**
     * Since 2.7.0 (audit ZFZ-L4): the credentials minted at approval whose token was never fetched (family => credential
     * id): the request's own credential while it is approved and not consumed, or each approved family's.
     *
     * @return array<string, string>
     */
    public function getUnclaimedCredentials(): array
    {
        if ($this->status !== DeviceAuthorizationStatus::Approved) {
            return [];
        }
        if ($this->families === null) {
            return $this->credentialId !== null ? [$this->scopeFamily => $this->credentialId] : [];
        }
        $unclaimed = [];
        foreach ($this->families as $entry) {
            if ($entry['state'] === self::FAMILY_APPROVED && $entry['credentialId'] !== null) {
                $unclaimed[$entry['family']] = $entry['credentialId'];
            }
        }

        return $unclaimed;
    }

    /**
     * Since 2.7.0: whether every offered family of a multi-family request was answered to the device (issued or
     * closed), so the request can go.
     */
    public function allFamiliesAnswered(): bool
    {
        foreach ($this->families ?? [] as $entry) {
            if (!in_array($entry['state'], [self::FAMILY_ISSUED, self::FAMILY_CLOSED], true)) {
                return false;
            }
        }

        return true;
    }

    /** Since 2.2.0: the requested scope family. */
    public function getScopeFamily(): string
    {
        return $this->scopeFamily;
    }

    /**
     * Since 2.19.0 (Beacon #160): how the person who approved the request signed in ({@see SignInMethods}; null = not
     * approved yet, or approved before 2.19.0).
     */
    public function getSignInMethod(): ?string
    {
        return $this->signInMethod;
    }

    /** Since 2.2.0 (audit ZBV-M1): the user id of the token the device presented, or null. */
    public function getLinkOwnerId(): ?string
    {
        return $this->linkOwnerId;
    }

    /** Since 2.2.0: the device key the issued token gets. */
    public function getDeviceKey(): ?string
    {
        return $this->deviceKey;
    }

    /**
     * Since 2.2.0: the requested scope values of the request's family.
     *
     * @return list<string>
     */
    public function getScopeValues(): array
    {
        return $this->scopeFamily === DeviceScopeFamily::TIME ? ClientScope::values($this->getScopes()) : $this->scopes;
    }

    /** Request id (UUID). */
    public function getId(): string
    {
        return $this->id;
    }

    /** SHA-256 of the device code. */
    public function getDeviceCodeHash(): string
    {
        return $this->deviceCodeHash;
    }

    /** SHA-256 of the normalised user code. */
    public function getUserCodeHash(): string
    {
        return $this->userCodeHash;
    }

    /** Client asking for access. */
    public function getClientType(): ClientType
    {
        return $this->clientType;
    }

    /** IPv4 /24 or IPv6 /64 of the device that started the request (null when unknown). */
    public function getIpPrefix(): ?string
    {
        return $this->ipPrefix;
    }

    /** Name the client sent (shown to the user before approval). */
    public function getClientName(): string
    {
        return $this->clientName;
    }

    /**
     * Requested time scopes (since 2.2.0 none for a request of another scope family).
     *
     * @return list<ClientScope>
     */
    public function getScopes(): array
    {
        return $this->scopeFamily === DeviceScopeFamily::TIME ? ClientScope::normalize($this->scopes) : [];
    }

    /** Current state. */
    public function getStatus(): DeviceAuthorizationStatus
    {
        return $this->status;
    }

    /** User who decided (null while pending). */
    public function getUser(): ?object
    {
        return $this->user;
    }

    /** Credential issued on approval. */
    public function getCredentialId(): ?string
    {
        return $this->credentialId;
    }

    /** Expiry time. */
    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /** Creation time. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Last token poll of the device. */
    public function getLastPolledAt(): ?DateTimeImmutable
    {
        return $this->lastPolledAt;
    }

    /** Whether the request expired at the given time. */
    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    /**
     * Marks the request approved by the user with the credential the host issued.
     *
     * @param string|null $deviceKey Since 2.2.0: the device key given to the host (kept when null)
     * @param string|null $signInMethod Since 2.19.0: how the person signed in ({@see SignInMethods}; checked by the caller; null = not recorded)
     */
    public function approve(object $user, string $credentialId, ?string $deviceKey = null, ?string $signInMethod = null): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->signInMethod = $signInMethod;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->deviceKey = $deviceKey ?? $this->deviceKey;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = DeviceAuthorizationStatus::Approved;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->user = $user;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->credentialId = $credentialId;
    }

    /**
     * Marks the request denied by the user.
     */
    public function deny(object $user): void
    {
        if ($this->families !== null) {
            $families = $this->families;
            foreach ($families as $index => $entry) {
                $families[$index]['state'] = self::FAMILY_DENIED;
            }
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->families = $families;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = DeviceAuthorizationStatus::Denied;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->user = $user;
    }

    /**
     * Records a token poll.
     */
    public function polled(DateTimeImmutable $at): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->lastPolledAt = $at;
    }
}
