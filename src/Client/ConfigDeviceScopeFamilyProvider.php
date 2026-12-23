<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;

use function array_key_exists;
use function array_values;
use function is_array;
use function sprintf;

/**
 * Since 2.2.0: the scope families of `client_api.device_flow.scope_families` (key => {label, scopes: {value: label}};
 * since 2.13.0 also `exchange` and `exchange_scopes`, both absent by default; since 2.15.0 also `session_idle_ttl` and
 * `session_absolute_ttl`, both null by default).
 * The value objects are built per call (stateless, FrankenPHP worker safe).
 */
final readonly class ConfigDeviceScopeFamilyProvider implements DeviceScopeFamilyProviderInterface
{
    /**
     * @param array<string, array{label: string, scopes: array<string, string>, exchange?: string, exchange_scopes?: mixed, session_idle_ttl?: int|null, session_absolute_ttl?: int|null}> $families
     */
    public function __construct(private array $families = [])
    {
    }

    /**
     * The configured families.
     *
     * @throws InvalidArgumentException On a malformed family (the configuration tree builds them once, so the container build fails first)
     *
     * @return list<DeviceScopeFamily>
     */
    public function scopeFamilies(): iterable
    {
        $families = [];
        foreach ($this->families as $key => $family) {
            $exchange = DeviceFamilyExchange::from($family['exchange'] ?? DeviceFamilyExchange::Allowed->value);
            $scopes   = $family['exchange_scopes'] ?? [];
            // Never read as "everything": an empty (or null) list, or a list without `exchange: limited`, is a mistake.
            if (!is_array($scopes) || (array_key_exists('exchange_scopes', $family) && $exchange !== DeviceFamilyExchange::Limited)) {
                throw new InvalidArgumentException(sprintf('exchange_scopes of the device scope family "%s" must be a list of its scopes, set together with "exchange: limited".', $key));
            }
            $families[] = new DeviceScopeFamily($key, $family['label'], $family['scopes'], $exchange, array_values($scopes), $family['session_idle_ttl'] ?? null, $family['session_absolute_ttl'] ?? null);
        }

        return $families;
    }
}
