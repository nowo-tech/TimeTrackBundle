<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;

use function array_key_first;
use function array_keys;
use function count;
use function is_string;
use function mb_strlen;
use function strlen;

/**
 * Since 1.13: one host tenant scope a user tracks time in (e.g. Beacon `org-<uuid>`), with its display label and,
 * optionally, the IANA time zone its periods are cut in.
 *
 * Since 2.8.0 (Beacon spec 273, TT-1) a scope may also carry its own timesheet periods: `$periods` maps the local date
 * (`Y-m-d`) from which a period kind applies to that kind, ascending. The first key is the first period of the scope:
 * a period that starts before it does not exist (no timesheet, no lock). A change of kind happens on a date that starts
 * a period of both kinds (the day after the last period of the previous kind ends: no overlap, no gap); use
 * {@see self::nextChangeDate()} to find one. Empty (the default) = `timesheets.period` from any date, as before 2.8.
 */
final readonly class TimesheetScope
{
    /** Longest scope key (the `scope_key` columns). */
    public const MAX_KEY_LENGTH = 64;

    /** Since 2.8.0: most period changes one scope may list. */
    public const MAX_PERIOD_CHANGES = 120;

    /**
     * Since 1.24.1 (REQ-SEC-006, audit OM TT-L2) a key with an edge space, another blank, a control, format or invisible
     * character or invalid UTF-8 is accepted here but never used: the bundle leaves such a scope out with a warning
     * ({@see ScopeKeys::usableScopes()}), so a legacy host key never fails a request.
     *
     * @param array<string, TimesheetPeriodKind> $periods Since 2.8.0: since when each period kind applies, `'Y-m-d' => kind`,
     *                                                    ascending (empty = `timesheets.period` from any date)
     *
     * @throws InvalidArgumentException When the key is longer than {@see self::MAX_KEY_LENGTH} bytes, or (since 2.8.0)
     *                                  the periods break a rule: a key that is not a `Y-m-d` date in the supported
     *                                  window starting a period of its kind (a Monday for `week`, the 1st for `month`),
     *                                  keys not ascending, a change of kind on a date that does not also start a period
     *                                  of the previous kind, more than {@see self::MAX_PERIOD_CHANGES} entries
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $timezone = null,
        public array $periods = [],
    ) {
        if (strlen($key) > self::MAX_KEY_LENGTH || mb_strlen($label) > 255) {
            throw new InvalidArgumentException('Scope key or label too long.');
        }
        self::validatePeriods($periods);
    }

    /**
     * Since 2.8.0: the period kind in force on a local date (`Y-m-d`), or null before the first period of the scope.
     * Without periods, null too: the caller applies `timesheets.period` ({@see self::hasOwnPeriods()}).
     *
     * @throws InvalidArgumentException When the date is not a valid `Y-m-d`
     */
    public function periodKindOn(string $localDate): ?TimesheetPeriodKind
    {
        Period::date($localDate);
        $kind = null;
        foreach ($this->periods as $since => $periodKind) {
            if ((string) $since > $localDate) {
                break;
            }
            $kind = $periodKind;
        }

        return $kind;
    }

    /**
     * Since 2.8.0: whether the scope carries its own periods (false = `timesheets.period` from any date).
     */
    public function hasOwnPeriods(): bool
    {
        return $this->periods !== [];
    }

    /**
     * Since 2.8.0: the first local date of the first period of the scope, or null without own periods.
     */
    public function firstPeriodStart(): ?string
    {
        $first = array_key_first($this->periods);

        return $first === null ? null : (string) $first;
    }

    /**
     * Since 2.8.0: the first date on or after `$onOrAfter` on which a scope may change from one period kind to the
     * other (a date that starts a period of both kinds), for a host settings page.
     *
     * @throws InvalidArgumentException When the date is not a valid `Y-m-d` or no such date exists in the supported window
     */
    public static function nextChangeDate(string $onOrAfter): string
    {
        for ($day = Period::date($onOrAfter); $day->format('Y-m-d') <= Period::MAX_DATE; $day = $day->modify('+1 day')) {
            if ($day->format('j') === '1' && $day->format('N') === '1') {
                return $day->format('Y-m-d');
            }
        }

        throw new InvalidArgumentException('No change date in the supported window.');
    }

    /**
     * Since 2.8.0: whether a local date starts a period of the kind.
     */
    public static function startsPeriod(TimesheetPeriodKind $kind, string $localDate): bool
    {
        return Period::containing($kind, $localDate)->start === $localDate;
    }

    /**
     * @param array<mixed, mixed> $periods
     *
     * @throws InvalidArgumentException
     */
    private static function validatePeriods(array $periods): void
    {
        if (count($periods) > self::MAX_PERIOD_CHANGES) {
            throw new InvalidArgumentException('Too many period changes.');
        }
        $previousDate = null;
        $previousKind = null;
        foreach (array_keys($periods) as $since) {
            $kind = $periods[$since];
            if (!is_string($since) || !$kind instanceof TimesheetPeriodKind) {
                throw new InvalidArgumentException('Periods must map Y-m-d dates to period kinds.');
            }
            Period::date($since);
            if (!Period::inWindow($since) || !self::startsPeriod($kind, $since)) {
                throw new InvalidArgumentException('A period change must start a period of its kind inside the supported window.');
            }
            if ($previousDate !== null && $since <= $previousDate) {
                throw new InvalidArgumentException('Period changes must be in ascending order.');
            }
            if ($previousKind instanceof TimesheetPeriodKind && $previousKind !== $kind && !self::startsPeriod($previousKind, $since)) {
                throw new InvalidArgumentException('A change of period kind must fall right after the end of a period of the previous kind (no overlap, no gap).');
            }
            $previousDate = $since;
            $previousKind = $kind;
        }
    }
}
