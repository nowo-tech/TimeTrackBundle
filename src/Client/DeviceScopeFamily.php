<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;

use function array_intersect;
use function array_keys;
use function array_values;
use function get_debug_type;
use function is_string;
use function mb_strlen;
use function preg_match;
use function sprintf;
use function trim;

/**
 * Since 2.2.0 (Beacon Desktop BD-2): one **scope family** of the device flow, the set of scopes one client session token
 * may carry. TimeTrackBundle owns the `time` family ({@see self::TIME}, the {@see ClientScope}
 * cases); hosts register more (e.g. `chat` with `chat:read`, `chat:write`) through a
 * {@see DeviceScopeFamilyProviderInterface}. A token belongs to exactly one family: a `chat` token never opens the time
 * API and a `time` token never opens another family's API (deny by default).
 *
 * Framework-free value object, validated on construction.
 */
final readonly class DeviceScopeFamily
{
    /** The family TimeTrackBundle owns (the time client API); the default of every request that names none. */
    public const TIME = 'time';

    /** Family key: lower-case letter, then up to 31 lower-case letters, digits or `_`. */
    public const KEY_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';

    /** Scope value: `<resource>:<action>`, lower-case (e.g. `chat:read`), at most 96 characters. */
    public const SCOPE_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}:[a-z][a-z0-9_.-]{0,63}\z/';

    /** Since 2.15.0: the shortest session window of a family (as `clients.session_idle_ttl`). */
    public const SESSION_TTL_MIN = ClientApiSettings::SESSION_TTL_MIN;

    /**
     * Since 2.15.0 (audit ZPH-3): the shortest idle window of a family. The last use is refreshed at most every 300 s,
     * so a shorter window would end tokens in active use between two refreshes; 600 s leaves one full refresh interval.
     */
    public const SESSION_IDLE_TTL_MIN = 600;

    /** Since 2.15.0: the longest session window of a family (10 years, as `clients.session_absolute_ttl`). */
    public const SESSION_TTL_MAX = ClientApiSettings::SESSION_TTL_MAX;

    /** Longest label of a family or a scope. */
    public const LABEL_MAX_LENGTH = 200;

    /**
     * @param string $key Family key ({@see self::KEY_PATTERN})
     * @param string $label Name shown on the approval page (e.g. "Chat")
     * @param array<string, string> $scopes Scope value => label shown on the approval page, at least one
     * @param DeviceFamilyExchange $exchange Since 2.13.0: what the device token exchange may give of the family (default: every scope)
     * @param list<string> $exchangeScopes Since 2.13.0: the scopes it may give when `$exchange` is {@see DeviceFamilyExchange::Limited} (then at least one, all of the family); empty otherwise
     * @param int|null $sessionIdleTtl Since 2.15.0: idle window of the family's tokens in seconds ({@see self::SESSION_IDLE_TTL_MIN} to {@see self::SESSION_TTL_MAX}); null = `clients.session_idle_ttl`. It only shortens: the token uses the shorter of the two
     * @param int|null $sessionAbsoluteTtl Since 2.15.0: lifetime cap of the family's tokens after their issue time in seconds (same bounds); null = `clients.session_absolute_ttl` (with `session_sliding`) or `clients.token_ttl`. It only shortens
     *
     * @throws InvalidArgumentException On a malformed key, label or scope, exchange scopes that do not fit `$exchange` or the family, or (since 2.15.0) a session window out of bounds
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $scopes,
        public DeviceFamilyExchange $exchange = DeviceFamilyExchange::Allowed,
        public array $exchangeScopes = [],
        public ?int $sessionIdleTtl = null,
        public ?int $sessionAbsoluteTtl = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid device scope family key "%s" (expected %s).', $key, self::KEY_PATTERN));
        }
        $this->assertLabel($label, 'family "' . $key . '"');
        if ($scopes === []) {
            throw new InvalidArgumentException(sprintf('The device scope family "%s" has no scope.', $key));
        }
        foreach ($scopes as $scope => $scopeLabel) {
            // @phpstan-ignore function.alreadyNarrowedType (array keys of digits become integers)
            if (!is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid scope "%s" in the device scope family "%s" (expected %s).', (string) $scope, $key, self::SCOPE_PATTERN));
            }
            $this->assertLabel($scopeLabel, 'scope "' . $scope . '"');
        }
        if (($exchange === DeviceFamilyExchange::Limited) === ($exchangeScopes === [])) {
            throw new InvalidArgumentException(sprintf('The device scope family "%s" names exchange scopes if, and only if, its exchange is "limited".', $key));
        }
        foreach ($exchangeScopes as $scope) {
            // @phpstan-ignore function.alreadyNarrowedType (a host may break the phpdoc)
            if (!is_string($scope) || !isset($scopes[$scope])) {
                // @phpstan-ignore function.alreadyNarrowedType
                throw new InvalidArgumentException(sprintf('The exchange scope "%s" is not a scope of the device scope family "%s".', is_string($scope) ? $scope : get_debug_type($scope), $key));
            }
        }
        $windows = ['session_idle_ttl' => [$sessionIdleTtl, self::SESSION_IDLE_TTL_MIN], 'session_absolute_ttl' => [$sessionAbsoluteTtl, self::SESSION_TTL_MIN]];
        foreach ($windows as $name => [$seconds, $min]) {
            if ($seconds !== null && ($seconds < $min || $seconds > self::SESSION_TTL_MAX)) {
                throw new InvalidArgumentException(sprintf('The %s of the device scope family "%s" must be %d to %d seconds.', $name, $key, $min, self::SESSION_TTL_MAX));
            }
        }
    }

    /**
     * Since 2.15.0: whether the family sets its own session window (idle or cap).
     */
    public function hasSessionWindows(): bool
    {
        return $this->sessionIdleTtl !== null || $this->sessionAbsoluteTtl !== null;
    }

    /**
     * Since 2.13.0: the scope values the device token exchange may give, in declaration order: every one, those named
     * (limited) or none (denied).
     *
     * @return list<string>
     */
    public function exchangeableScopes(): array
    {
        return match ($this->exchange) {
            DeviceFamilyExchange::Allowed => $this->scopeValues(),
            DeviceFamilyExchange::Limited => array_values(array_intersect($this->scopeValues(), $this->exchangeScopes)),
            DeviceFamilyExchange::Denied  => [],
        };
    }

    /**
     * Whether the scope belongs to this family.
     */
    public function has(string $scope): bool
    {
        return isset($this->scopes[$scope]);
    }

    /**
     * The scope values, in declaration order.
     *
     * @return list<string>
     */
    public function scopeValues(): array
    {
        return array_keys($this->scopes);
    }

    /**
     * Label of a scope of the family (the value itself when unknown).
     */
    public function labelOf(string $scope): string
    {
        return $this->scopes[$scope] ?? $scope;
    }

    /**
     * Whether a string is a well-formed family key.
     */
    public static function isKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }

    private function assertLabel(mixed $label, string $what): void
    {
        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > self::LABEL_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/u', $label) === 1) {
            throw new InvalidArgumentException(sprintf('The label of the device scope %s must be 1 to %d characters without control characters.', $what, self::LABEL_MAX_LENGTH));
        }
    }
}
