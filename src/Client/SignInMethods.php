<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;

use function implode;
use function in_array;
use function preg_match;
use function sprintf;

/**
 * Since 2.19.0 (Beacon #160): how a client session was started, stored on the session ({@see ClientToken::getSignInMethod()})
 * and on the device request it came from. The kit records `app_password` (`POST login`) and `device_code` (the device
 * flow); a host that approves a request for a person who signed in another way passes its own value to
 * {@see DeviceAuthorizationService::approve()} (Beacon: `browser` or `password`). The allowed values are
 * `client_api.sign_in_methods` (default {@see self::DEFAULTS}); any other value is refused. A session stored before
 * 2.19.0 has none: it is listed and exported as {@see self::UNKNOWN}.
 *
 * Immutable and built once from the configuration (FrankenPHP worker mode, kernel reset false).
 */
final readonly class SignInMethods
{
    /** `POST login` with a host credential (an app password). */
    public const APP_PASSWORD = 'app_password';

    /** The device flow: the person typed the device's code on the approval page. */
    public const DEVICE_CODE = 'device_code';

    /** The host signed the person in through the browser (host value). */
    public const BROWSER = 'browser';

    /** The host signed the person in with an in-app password form (host value). */
    public const PASSWORD = 'password';

    /** The label of a session stored before 2.19.0 (never stored, never allowed). */
    public const UNKNOWN = 'unknown';

    /** The default `client_api.sign_in_methods`. */
    public const DEFAULTS = [self::APP_PASSWORD, self::DEVICE_CODE, self::BROWSER, self::PASSWORD];

    /** The values the kit records itself: always allowed (the configuration must list them). */
    public const KIT = [self::APP_PASSWORD, self::DEVICE_CODE];

    /** A value: lowercase letters, digits and underscores, starting with a letter, 32 characters at most (the column). */
    public const PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** Prefix of the translation keys (domain `NowoTimeTrackBundle`): `sign_in_method.<value>`. */
    public const TRANSLATION_PREFIX = 'sign_in_method.';

    /**
     * @param list<string> $allowed The allowed values (`client_api.sign_in_methods`; checked by the configuration)
     */
    public function __construct(
        private array $allowed = self::DEFAULTS,
    ) {
    }

    /**
     * The allowed values.
     *
     * @return list<string>
     */
    public function allowed(): array
    {
        return $this->allowed;
    }

    /**
     * Returns the value when it is allowed.
     *
     * @throws InvalidArgumentException When the value is not one of the allowed values
     */
    public function assertAllowed(string $method): string
    {
        if (!in_array($method, $this->allowed, true)) {
            throw new InvalidArgumentException(sprintf('Unknown sign-in method "%s"; allowed: %s (client_api.sign_in_methods).', $method, implode(', ', $this->allowed)));
        }

        return $method;
    }

    /**
     * Returns the value when it is well-formed ({@see self::PATTERN}), allowed or not: a session inherits the value its
     * device already holds, though the value was removed from the configuration since.
     *
     * @throws InvalidArgumentException When the value is not well-formed
     */
    public static function assertWellFormed(string $method): string
    {
        if (preg_match(self::PATTERN, $method) !== 1) {
            throw new InvalidArgumentException(sprintf('Malformed sign-in method "%s": lowercase letters, digits and underscores, 32 characters at most.', $method));
        }

        return $method;
    }

    /**
     * The value to show or export for a stored one: the value, or {@see self::UNKNOWN} for a session stored before 2.19.0.
     */
    public static function labelOf(?string $method): string
    {
        return $method ?? self::UNKNOWN;
    }

    /**
     * The translation key of a stored value (domain `NowoTimeTrackBundle`). The bundle translates the default values and
     * `unknown`; a host value needs its own `sign_in_method.<value>` key.
     */
    public static function translationKeyOf(?string $method): string
    {
        return self::TRANSLATION_PREFIX . self::labelOf($method);
    }
}
