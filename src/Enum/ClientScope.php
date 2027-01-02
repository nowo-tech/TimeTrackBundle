<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Enum;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientAuthResult;

use function array_filter;
use function array_map;
use function array_values;
use function get_debug_type;
use function is_string;
use function sprintf;

/**
 * Fixed scope set of the client API session tokens (contract v0.2 §1). Scopes added after 1.12 always need an explicit
 * grant ({@see self::defaults()}).
 */
enum ClientScope: string
{
    case TimerRead   = 'timer:read';
    case TimerWrite  = 'timer:write';
    case TasksRead   = 'tasks:read';
    case EntriesRead = 'entries:read';
    /** Since 1.13: `GET workday` (R-GDPR §8). Explicit grant only. */
    case WorkdayRead = 'workday:read';
    /** Since 1.13: workday actions. Explicit grant only. */
    case WorkdayWrite = 'workday:write';
    /** Since 1.13: `GET balance`. Explicit grant only. */
    case BalanceRead = 'balance:read';
    /** Since 1.13: `GET timesheets`. Explicit grant only. */
    case TimesheetRead = 'timesheet:read';
    /** Since 1.13: submit / withdraw. Explicit grant only. */
    case TimesheetWrite = 'timesheet:write';
    /** Since 1.14: `POST entries` (manual and calendar entries). Explicit grant only. */
    case EntriesWrite = 'entries:write';
    /** Since 1.14: calendar connections, suggestions and `resolve-keys`. Explicit grant only. */
    case SuggestionsRead = 'suggestions:read';
    /** Since 1.14: accept / dismiss suggestions, revoke a calendar connection. Explicit grant only. */
    case SuggestionsWrite = 'suggestions:write';
    /** Since 1.14: `GET me/meetings` (spec 210). Explicit grant only (one re-consent of existing desktops, Q-O17). */
    case MeetingsRead = 'meetings:read';
    /**
     * Since 1.26: activity monitoring (contract §24, spec 199) — acknowledge the notice, upload screenshots and activity,
     * discard. Explicit grant only, never a default: request it in the device flow when `GET me.monitoring` is present.
     */
    case MonitoringWrite = 'monitoring:write';
    /**
     * Since 2.18.0 (Beacon #797, desktop identity token): opens the identity routes only (`GET me`, `GET me/capabilities`,
     * `POST device/exchange`, `POST device/code` with a Bearer, `POST logout`, the updater), never a time-data route.
     * Never a default, never granted by a password login, granted to `desktop` clients only and only while
     * `client_api.identity_scope.enabled` is true; on a token with time-data scopes it is implied, not listed.
     */
    case IdentityRead = 'identity:read';

    /**
     * Every scope.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }

    /**
     * Since 1.13: the default grant — the pre-1.13 scope set (`timer:read`, `timer:write`, `tasks:read`,
     * `entries:read`). A token without stored scopes (issued before 1.9) and a credential that names none get these:
     * the 1.13 and 1.14 scopes always need an explicit grant (contract Q-O14).
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [self::TimerRead, self::TimerWrite, self::TasksRead, self::EntriesRead];
    }

    /**
     * Known scopes of a stored list (token, device request): unknown values are dropped, duplicates removed, order of
     * {@see self::cases()}. Only an absent list (null, a token issued before 1.9) means the default scopes ({@see self::defaults()}, the pre-1.13 set since 1.13): a list that holds
     * no known scope grants none, never every scope.
     *
     * @param iterable<mixed>|null $values Scope strings (or enum cases); null = the default scopes
     *
     * @return list<self>
     */
    public static function normalize(?iterable $values): array
    {
        if ($values === null) {
            return self::defaults();
        }

        $wanted = [];
        foreach ($values as $value) {
            $scope = $value instanceof self ? $value : (is_string($value) ? self::tryFrom($value) : null);
            if ($scope instanceof self) {
                $wanted[$scope->value] = true;
            }
        }

        return array_values(array_filter(self::cases(), static fn (self $scope): bool => isset($wanted[$scope->value])));
    }

    /**
     * Scopes of a requested list (device flow, host {@see ClientAuthResult}): null means the
     * default scopes (since 1.13 the pre-1.13 set); an empty list, or any unknown value, is rejected so a misspelled or future scope never widens a grant.
     *
     * @param array<mixed>|null $values Scope strings (or enum cases); null = the default scopes
     *
     * @throws InvalidArgumentException When the list is empty or holds an unknown value
     *
     * @return list<self>
     */
    public static function fromRequested(?array $values): array
    {
        if ($values === null) {
            return self::defaults();
        }

        foreach ($values as $value) {
            if (!$value instanceof self && (!is_string($value) || self::tryFrom($value) === null)) {
                throw new InvalidArgumentException(sprintf('Unknown client API scope "%s".', is_string($value) ? $value : get_debug_type($value)));
            }
        }

        if ($values === []) {
            throw new InvalidArgumentException('The client API scope list is empty (omit it to grant the default scopes).');
        }

        return self::normalize($values);
    }

    /**
     * Since 1.26 (Beacon Q5): the scopes a password login (app password, `POST login`) may grant — the list without
     * `monitoring:write`, which only the device flow (the user's explicit approval on the consent page) can grant, and
     * since 2.18.0 without `identity:read`.
     *
     * @param list<self> $scopes
     *
     * @return list<self>
     */
    public static function grantableByPassword(array $scopes): array
    {
        // Since 2.18.0 also without `identity:read`: a password login never issues an identity token.
        return array_values(array_filter($scopes, static fn (self $scope): bool => $scope !== self::MonitoringWrite && $scope !== self::IdentityRead));
    }

    /**
     * Since 2.18.0: whether a scope value opens time data (every scope but `identity:read`).
     */
    public static function isDataValue(string $scope): bool
    {
        return $scope !== self::IdentityRead->value;
    }

    /**
     * Since 2.18.0: whether a list of scope values holds at least one time-data scope ({@see self::isDataValue()}).
     *
     * @param list<string> $scopes
     */
    public static function holdsDataValue(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (self::isDataValue($scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scope values of a list of scopes.
     *
     * @param list<self> $scopes
     *
     * @return list<string>
     */
    public static function values(array $scopes): array
    {
        return array_map(static fn (self $scope): string => $scope->value, $scopes);
    }
}
