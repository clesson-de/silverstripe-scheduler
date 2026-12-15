<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use SilverStripe\Core\Injector\Injectable;

/**
 * Turns a five-part cron expression into a short, translated sentence such as
 * "every 5 minutes" or "daily at 02:00".
 *
 * Recognises the presets offered by CronScheduleField (every N minutes,
 * hourly, daily, weekly, monthly) plus a few common variants. Any expression
 * that does not match one of them is returned unchanged, so nothing is ever
 * described incorrectly.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class CronDescriber
{
    use Injectable;

    /**
     * Cron weekday numbers (0 and 7 = Sunday) mapped to translation keys,
     * listed in display order starting with Monday.
     */
    private const array WEEKDAY_KEYS = [
        1 => 'MON',
        2 => 'TUE',
        3 => 'WED',
        4 => 'THU',
        5 => 'FRI',
        6 => 'SAT',
        0 => 'SUN',
    ];

    /** English defaults for the weekday abbreviations. */
    private const array WEEKDAY_DEFAULTS = [
        'MON' => 'Mon',
        'TUE' => 'Tue',
        'WED' => 'Wed',
        'THU' => 'Thu',
        'FRI' => 'Fri',
        'SAT' => 'Sat',
        'SUN' => 'Sun',
    ];

    /** Minimum number of consecutive weekdays rendered as a range ("Mon–Fri"). */
    private const int MIN_RANGE_LENGTH = 3;

    /** Number of fields in a standard cron expression. */
    private const int CRON_PARTS = 5;

    /**
     * Returns a human-readable description of the expression, or the
     * expression itself when it cannot be described reliably.
     *
     * @param string $expression
     * @return string
     */
    public function describe(string $expression): string
    {
        $expression = trim($expression);
        $parts = preg_split('/\s+/', $expression) ?: [];
        if (count($parts) !== self::CRON_PARTS) {
            return $expression;
        }
        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = $parts;
        if ($month !== '*') {
            return $expression;
        }

        $description = $this->describeSubDaily($minute, $hour, $dayOfMonth, $dayOfWeek)
            ?? $this->describeDaily($minute, $hour, $dayOfMonth, $dayOfWeek);

        return $description ?? $expression;
    }

    /**
     * Handles schedules that run several times per day.
     *
     * @param string $minute
     * @param string $hour
     * @param string $dayOfMonth
     * @param string $dayOfWeek
     * @return string|null
     */
    private function describeSubDaily(string $minute, string $hour, string $dayOfMonth, string $dayOfWeek): ?string
    {
        if ($dayOfMonth !== '*' || $dayOfWeek !== '*') {
            return null;
        }

        if ($hour === '*') {
            if ($minute === '*') {
                return _t(__CLASS__ . '.EVERY_MINUTE', 'every minute');
            }
            if (preg_match('/^\*\/(\d+)$/', $minute, $m)) {
                $n = (int) $m[1];
                return $n === 1
                    ? _t(__CLASS__ . '.EVERY_MINUTE', 'every minute')
                    : _t(__CLASS__ . '.EVERY_N_MINUTES', 'every {n} minutes', ['n' => $n]);
            }
            if ($this->isNumber($minute, 59)) {
                return (int) $minute === 0
                    ? _t(__CLASS__ . '.HOURLY', 'hourly on the hour')
                    : _t(__CLASS__ . '.HOURLY_AT', 'hourly at :{minute}', ['minute' => $this->pad($minute)]);
            }
            return null;
        }

        if (preg_match('/^\*\/(\d+)$/', $hour, $m) && $this->isNumber($minute, 59)) {
            return _t(
                __CLASS__ . '.EVERY_N_HOURS',
                'every {n} hours at :{minute}',
                ['n' => (int) $m[1], 'minute' => $this->pad($minute)]
            );
        }

        return null;
    }

    /**
     * Handles schedules that run at fixed times on certain days.
     *
     * @param string $minute
     * @param string $hour
     * @param string $dayOfMonth
     * @param string $dayOfWeek
     * @return string|null
     */
    private function describeDaily(string $minute, string $hour, string $dayOfMonth, string $dayOfWeek): ?string
    {
        if (!$this->isNumber($minute, 59) || !preg_match('/^\d+(,\d+)*$/', $hour)) {
            return null;
        }
        $hours = array_map('intval', explode(',', $hour));
        foreach ($hours as $h) {
            if ($h > 23) {
                return null;
            }
        }
        $time = implode(', ', array_map(
            fn(int $h): string => $this->pad((string) $h) . ':' . $this->pad($minute),
            $hours
        ));

        if ($dayOfMonth === '*' && $dayOfWeek === '*') {
            return _t(__CLASS__ . '.DAILY_AT', 'daily at {time}', ['time' => $time]);
        }

        if ($dayOfMonth === '*') {
            $days = $this->parseWeekdays($dayOfWeek);
            if ($days === null) {
                return null;
            }
            if (count($days) === count(self::WEEKDAY_KEYS)) {
                return _t(__CLASS__ . '.DAILY_AT', 'daily at {time}', ['time' => $time]);
            }
            return _t(
                __CLASS__ . '.WEEKDAYS_AT',
                '{days} at {time}',
                ['days' => $this->formatWeekdays($days), 'time' => $time]
            );
        }

        if ($dayOfWeek === '*' && $this->isNumber($dayOfMonth, 31) && (int) $dayOfMonth > 0) {
            return _t(
                __CLASS__ . '.MONTHLY_AT',
                'monthly on day {day} at {time}',
                ['day' => (int) $dayOfMonth, 'time' => $time]
            );
        }

        return null;
    }

    /**
     * Parses a weekday field made of numbers, lists and ranges ("1-5,0")
     * into a set of weekday numbers (0–6), or null if unsupported.
     *
     * @param string $field
     * @return int[]|null
     */
    private function parseWeekdays(string $field): ?array
    {
        if (!preg_match('/^\d+(-\d+)?(,\d+(-\d+)?)*$/', $field)) {
            return null;
        }
        $days = [];
        foreach (explode(',', $field) as $chunk) {
            $bounds = array_map('intval', explode('-', $chunk));
            $from = $bounds[0];
            $to = $bounds[1] ?? $from;
            if ($from > 7 || $to > 7 || $from > $to) {
                return null;
            }
            for ($d = $from; $d <= $to; $d++) {
                $days[$d % 7] = true;
            }
        }
        return array_keys($days);
    }

    /**
     * Formats weekday numbers in Monday-first order, collapsing runs of
     * consecutive days into a range.
     *
     * @param int[] $days
     * @return string
     */
    private function formatWeekdays(array $days): string
    {
        $ordered = array_values(array_filter(
            array_keys(self::WEEKDAY_KEYS),
            static fn(int $d): bool => in_array($d, $days, true)
        ));
        $positions = array_flip(array_keys(self::WEEKDAY_KEYS));

        $groups = [];
        foreach ($ordered as $day) {
            $last = count($groups) - 1;
            if ($last >= 0 && $positions[end($groups[$last])] + 1 === $positions[$day]) {
                $groups[$last][] = $day;
            } else {
                $groups[] = [$day];
            }
        }

        $labels = [];
        foreach ($groups as $group) {
            if (count($group) >= self::MIN_RANGE_LENGTH) {
                $labels[] = $this->weekdayLabel($group[0]) . '–' . $this->weekdayLabel(end($group));
                continue;
            }
            foreach ($group as $day) {
                $labels[] = $this->weekdayLabel($day);
            }
        }
        return implode(', ', $labels);
    }

    /**
     * @param int $day
     * @return string
     */
    private function weekdayLabel(int $day): string
    {
        $key = self::WEEKDAY_KEYS[$day];
        return _t(__CLASS__ . '.' . $key, self::WEEKDAY_DEFAULTS[$key]);
    }

    /**
     * @param string $value
     * @param int $max
     * @return bool
     */
    private function isNumber(string $value, int $max): bool
    {
        return preg_match('/^\d+$/', $value) === 1 && (int) $value <= $max;
    }

    /**
     * @param string $value
     * @return string
     */
    private function pad(string $value): string
    {
        return str_pad((string) (int) $value, 2, '0', STR_PAD_LEFT);
    }
}
