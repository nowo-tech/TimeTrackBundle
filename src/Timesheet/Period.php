<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Timesheet;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;

use function checkdate;
use function preg_match;
use function sprintf;

/**
 * Since 1.13: one timesheet period: an ISO week (Monday to Sunday, key `2026-W45`) or a calendar month (key
 * `2026-11`), as local dates (inclusive). An entry belongs to the period of its local start date (contract §5.1).
 */
final readonly class Period
{
    /** `2026-W45` (ISO year, two-digit ISO week). */
    public const WEEK_KEY_PATTERN = '/^(\d{4})-W(\d{2})$/D';

    /** `2026-11`. */
    public const MONTH_KEY_PATTERN = '/^(\d{4})-(\d{2})$/D';

    /** `2026-11-05`. */
    public const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/D';

    /** First local date a period key or a balance range may name (sane window; GB-M1). */
    public const MIN_DATE = '2000-01-01';

    /** Last local date a period key or a balance range may name (sane window; GB-M1). */
    public const MAX_DATE = '2099-12-31';

    /**
     * @param string $start First local date (Y-m-d)
     * @param string $end Last local date (Y-m-d, inclusive)
     */
    private function __construct(
        public TimesheetPeriodKind $kind,
        public string $key,
        public string $start,
        public string $end,
    ) {
    }

    /**
     * The period that contains a local date.
     *
     * @throws InvalidArgumentException When the date is not a valid `Y-m-d`
     */
    public static function containing(TimesheetPeriodKind $kind, string $localDate): self
    {
        $date = self::date($localDate);
        if ($kind === TimesheetPeriodKind::Month) {
            return self::parse($kind, $date->format('Y-m'));
        }

        return self::parse($kind, sprintf('%s-W%s', $date->format('o'), $date->format('W')));
    }

    /**
     * The period of a key (`2026-W45` or `2026-11`) inside the sane window ({@see self::MIN_DATE} – {@see self::MAX_DATE}).
     *
     * @throws InvalidArgumentException When the key does not match the kind, does not exist (week 53 of a 52-week year)
     *                                  or lies outside the window
     */
    public static function fromKey(TimesheetPeriodKind $kind, string $key): self
    {
        $period = self::parse($kind, $key);
        if (!self::inWindow($period->start) || !self::inWindow($period->end)) {
            throw new InvalidArgumentException('Period outside the supported window.');
        }

        return $period;
    }

    /**
     * Since 2.8.0 (Beacon spec 273, TT-1): the period of a key of either shape (`2026-W45` is a week, `2026-11` a month)
     * inside the sane window. Whether that kind is in force in a scope on the period's start is the caller's check
     * ({@see TimesheetService::period()}).
     *
     * @throws InvalidArgumentException When the key has neither shape, does not exist or lies outside the window
     */
    public static function fromAnyKey(string $key): self
    {
        return self::fromKey(preg_match(self::WEEK_KEY_PATTERN, $key) === 1 ? TimesheetPeriodKind::Week : TimesheetPeriodKind::Month, $key);
    }

    /**
     * Whether a local date (`Y-m-d`) lies in the sane window ({@see self::MIN_DATE} – {@see self::MAX_DATE}).
     */
    public static function inWindow(string $localDate): bool
    {
        return $localDate >= self::MIN_DATE && $localDate <= self::MAX_DATE;
    }

    /**
     * The period of a key, without the window check (periods of stored dates).
     */
    private static function parse(TimesheetPeriodKind $kind, string $key): self
    {
        if ($kind === TimesheetPeriodKind::Week) {
            if (preg_match(self::WEEK_KEY_PATTERN, $key, $m) !== 1) {
                throw new InvalidArgumentException('Invalid week key.');
            }
            $year  = (int) $m[1];
            $week  = (int) $m[2];
            $start = (new DateTimeImmutable('@0'))->setTimezone(new DateTimeZone('UTC'))->setISODate($year, $week, 1);
            if ($week < 1 || (int) $start->format('o') !== $year || (int) $start->format('W') !== $week) {
                throw new InvalidArgumentException('Invalid week key.');
            }

            return new self($kind, $key, $start->format('Y-m-d'), $start->modify('+6 days')->format('Y-m-d'));
        }

        if (preg_match(self::MONTH_KEY_PATTERN, $key, $m) !== 1 || !checkdate((int) $m[2], 1, (int) $m[1])) {
            throw new InvalidArgumentException('Invalid month key.');
        }
        $start = self::date($key . '-01');

        return new self($kind, $key, $start->format('Y-m-d'), $start->format('Y-m-t'));
    }

    /**
     * The period right before this one.
     */
    public function previous(): self
    {
        return self::containing($this->kind, self::date($this->start)->modify('-1 day')->format('Y-m-d'));
    }

    /**
     * The period right after this one.
     */
    public function next(): self
    {
        return self::containing($this->kind, self::date($this->end)->modify('+1 day')->format('Y-m-d'));
    }

    /**
     * Whether a local date (`Y-m-d`) is inside the period.
     */
    public function contains(string $localDate): bool
    {
        return $localDate >= $this->start && $localDate <= $this->end;
    }

    /**
     * First instant of the period in a time zone (local midnight of the first day).
     */
    public function startsAt(string $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($this->start . ' 00:00:00', new DateTimeZone($timezone));
    }

    /**
     * First instant after the period in a time zone (local midnight after the last day; exclusive end).
     */
    public function endsBefore(string $timezone): DateTimeImmutable
    {
        return (new DateTimeImmutable($this->end . ' 00:00:00', new DateTimeZone($timezone)))->modify('+1 day');
    }

    /**
     * The local dates of the period, in order.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        $dates = [];
        for ($day = self::date($this->start); $day->format('Y-m-d') <= $this->end; $day = $day->modify('+1 day')) {
            $dates[] = $day->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * A valid local date at UTC midnight.
     *
     * @throws InvalidArgumentException When the value is not a valid `Y-m-d`
     */
    public static function date(string $localDate): DateTimeImmutable
    {
        if (preg_match(self::DATE_PATTERN, $localDate, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Invalid date.');
        }

        return new DateTimeImmutable($localDate . ' 00:00:00', new DateTimeZone('UTC'));
    }
}
