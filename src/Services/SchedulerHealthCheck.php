<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask;
use Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * Detects setup problems that silently stop scheduled jobs from running and
 * reports them to the CMS: a missing CLI user for the runner/executor tasks
 * and a server cron that no longer invokes the runner.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class SchedulerHealthCheck
{
    use Configurable;
    use Injectable;

    /** Issue level that keeps jobs from running at all. */
    public const string LEVEL_ERROR = 'error';

    /** Issue level for a probable, but not certain, problem. */
    public const string LEVEL_WARNING = 'warning';

    /**
     * Minutes after the runner's last invocation before the cron is
     * considered broken. Should be a bit longer than the cron interval.
     *
     * @config
     */
    private static int $runner_max_age_minutes = 7;

    /** Seconds per minute, for age calculations. */
    private const int SECONDS_PER_MINUTE = 60;

    /**
     * Returns all detected issues, most severe first.
     *
     * @param \DateTimeInterface|null $now
     * @return array<int, array{level: string, code: string, title: string, message: string, command: string|null}>
     */
    public function getIssues(?\DateTimeInterface $now = null): array
    {
        $issues = [];
        foreach ([ScheduledJobExecuteTask::class, SchedulerRunTask::class] as $taskClass) {
            $issue = $this->checkCliUser($taskClass);
            if ($issue) {
                $issues[] = $issue;
            }
        }
        $issue = $this->checkRunnerHeartbeat($now ?? new \DateTimeImmutable());
        if ($issue) {
            $issues[] = $issue;
        }
        $issue = $this->checkAutoDisabledJobs();
        if ($issue) {
            $issues[] = $issue;
        }

        usort($issues, static fn(array $a, array $b): int => ($a['level'] === self::LEVEL_ERROR ? 0 : 1) <=> ($b['level'] === self::LEVEL_ERROR ? 0 : 1));
        return $issues;
    }

    /**
     * Reports jobs the scheduler disabled after repeated failures.
     *
     * @return array{level: string, code: string, title: string, message: string, command: string|null}|null
     */
    private function checkAutoDisabledJobs(): ?array
    {
        $jobs = ScheduledJob::get()->filter(['Enabled' => false, 'AutoDisabledAt:not' => null]);
        $count = $jobs->count();
        if ($count === 0) {
            return null;
        }
        $titles = [];
        foreach ($jobs as $job) {
            $titles[] = '„' . $job->getTitle() . '“';
        }
        return $this->issue(self::LEVEL_WARNING, 'jobs_auto_disabled', _t(
            __CLASS__ . '.JOBS_AUTO_DISABLED_TITLE',
            '{count} job(s) disabled automatically',
            ['count' => $count]
        ), _t(
            __CLASS__ . '.JOBS_AUTO_DISABLED',
            'These jobs failed {limit} times in a row and no longer run: {jobs}. Check the error in the list or the history, then re-enable the job.',
            ['limit' => ScheduledJob::getMaxConsecutiveFailures(), 'jobs' => implode(', ', $titles)]
        ));
    }

    /**
     * Returns the command the server cron has to run.
     *
     * @return string
     */
    public function getCronCommand(): string
    {
        return Director::baseFolder() . '/vendor/bin/sake tasks:scheduler-run';
    }

    /**
     * Checks that a task's `cli_user_email` is set and belongs to a member.
     *
     * @param class-string $taskClass
     * @return array{level: string, code: string, title: string, message: string, command: string|null}|null
     */
    private function checkCliUser(string $taskClass): ?array
    {
        $email = trim((string) $taskClass::config()->get('cli_user_email'));
        if ($email === '') {
            return $this->issue(self::LEVEL_ERROR, 'cli_user_missing', _t(
                __CLASS__ . '.CLI_USER_MISSING_TITLE',
                'CLI user is not configured'
            ), _t(
                __CLASS__ . '.CLI_USER_MISSING',
                '"{class}.cli_user_email" is not configured. Without it, the task cannot run from the command line and all jobs fail.',
                ['class' => $taskClass]
            ));
        }
        if (!Member::get()->filter('Email', $email)->exists()) {
            return $this->issue(self::LEVEL_ERROR, 'cli_user_unknown', _t(
                __CLASS__ . '.CLI_USER_UNKNOWN_TITLE',
                'CLI user does not exist'
            ), _t(
                __CLASS__ . '.CLI_USER_UNKNOWN',
                '"{class}.cli_user_email" is set to "{email}", but no member with this email exists.',
                ['class' => $taskClass, 'email' => $email]
            ));
        }
        return null;
    }

    /**
     * Checks that the runner task was invoked recently.
     *
     * @param \DateTimeInterface $now
     * @return array{level: string, code: string, title: string, message: string, command: string|null}|null
     */
    private function checkRunnerHeartbeat(\DateTimeInterface $now): ?array
    {
        $lastSeen = (string) SchedulerConfig::currentRecord()->RunnerLastSeenAt;
        if ($lastSeen === '') {
            return $this->issue(self::LEVEL_WARNING, 'runner_never_seen', _t(
                __CLASS__ . '.RUNNER_NEVER_SEEN_TITLE',
                'Scheduler runner has never been called'
            ), _t(
                __CLASS__ . '.RUNNER_NEVER_SEEN',
                'No job runs automatically yet. Set up a server cron that calls the runner every 5 minutes:'
            ), $this->getCronCommand());
        }

        $maxAgeMinutes = max(1, (int) static::config()->get('runner_max_age_minutes'));
        $ageMinutes = intdiv($now->getTimestamp() - (new \DateTimeImmutable($lastSeen))->getTimestamp(), self::SECONDS_PER_MINUTE);
        if ($ageMinutes <= $maxAgeMinutes) {
            return null;
        }
        return $this->issue(self::LEVEL_ERROR, 'runner_stale', _t(
            __CLASS__ . '.RUNNER_STALE_TITLE',
            'Scheduler runner is no longer called'
        ), _t(
            __CLASS__ . '.RUNNER_STALE',
            'The runner was last called {minutes} minutes ago ({date}), so jobs are no longer executed automatically. Please check the server cron:',
            ['minutes' => $ageMinutes, 'date' => DBDatetime::create_field('Datetime', $lastSeen)->Nice()]
        ), $this->getCronCommand());
    }

    /**
     * @param string $level
     * @param string $code
     * @param string $title Short heading.
     * @param string $message Plain-text explanation.
     * @param string|null $command Optional shell command that fixes the issue.
     * @return array{level: string, code: string, title: string, message: string, command: string|null}
     */
    private function issue(string $level, string $code, string $title, string $message, ?string $command = null): array
    {
        return ['level' => $level, 'code' => $code, 'title' => $title, 'message' => $message, 'command' => $command];
    }
}
