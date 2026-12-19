<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Constants;

/**
 * Available statuses for a ScheduledJobRun.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Constants
 */
class JobStatus
{
    /** The run is created but has not started yet. */
    public const PENDING = 'pending';
    /** The job is being executed right now. */
    public const RUNNING = 'running';
    /** The job finished with exit code 0. */
    public const SUCCESS = 'success';
    /** The job finished with an error or could not be started. */
    public const FAILURE = 'failure';
    /** The job exceeded its maximum runtime and was stopped. */
    public const TIMEOUT = 'timeout';
    /** The run was left out although the job was due. */
    public const SKIPPED = 'skipped';
    /** The run was stopped by a user. */
    public const CANCELLED = 'cancelled';

    /**
     * Returns all statuses as an associative array of value => translated label.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::PENDING => _t(__CLASS__ . '.PENDING', 'Pending'),
            self::RUNNING => _t(__CLASS__ . '.RUNNING', 'Running'),
            self::SUCCESS => _t(__CLASS__ . '.SUCCESS', 'Success'),
            self::FAILURE => _t(__CLASS__ . '.FAILURE', 'Failure'),
            self::TIMEOUT => _t(__CLASS__ . '.TIMEOUT', 'Timeout'),
            self::SKIPPED => _t(__CLASS__ . '.SKIPPED', 'Skipped'),
            self::CANCELLED => _t(__CLASS__ . '.CANCELLED', 'Cancelled'),
        ];
    }

    /**
     * Returns the translated label for a given status value.
     *
     * @param mixed $value
     * @return string
     */
    public static function label(mixed $value): string
    {
        $options = self::options();
        return $options[$value] ?? (string) $value;
    }
}
