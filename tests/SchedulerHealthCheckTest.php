<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Services\JobRunnerService;
use Clesson\Silverstripe\Scheduler\Services\SchedulerHealthCheck;
use Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask;
use Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Covers the setup checks shown above the job list: CLI user configuration
 * and the heartbeat of the runner task.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class SchedulerHealthCheckTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** Email of the member used as CLI user. */
    private const string CLI_EMAIL = 'cli-user@example.com';

    /** Starts from a valid setup with a freshly seen runner. */
    protected function setUp(): void
    {
        parent::setUp();
        Member::create(['Email' => self::CLI_EMAIL, 'FirstName' => 'CLI'])->write();
        ScheduledJobExecuteTask::config()->set('cli_user_email', self::CLI_EMAIL);
        SchedulerRunTask::config()->set('cli_user_email', self::CLI_EMAIL);
        SchedulerHealthCheck::config()->set('runner_max_age_minutes', 7);
        $this->setRunnerLastSeen('-2 minutes');
    }

    /** A complete, working setup reports nothing. */
    public function testHealthySetupHasNoIssues(): void
    {
        self::assertSame([], SchedulerHealthCheck::create()->getIssues());
    }

    /** A missing CLI user on the executor is reported as error. */
    public function testMissingCliUserIsError(): void
    {
        ScheduledJobExecuteTask::config()->set('cli_user_email', null);
        $issues = SchedulerHealthCheck::create()->getIssues();
        self::assertSame(['cli_user_missing'], array_column($issues, 'code'));
        self::assertSame(SchedulerHealthCheck::LEVEL_ERROR, $issues[0]['level']);
        self::assertStringContainsString(ScheduledJobExecuteTask::class, $issues[0]['message']);
    }

    /** A CLI user email without a matching member is reported as error. */
    public function testUnknownCliUserIsError(): void
    {
        SchedulerRunTask::config()->set('cli_user_email', 'nobody@example.com');
        self::assertSame(['cli_user_unknown'], array_column(SchedulerHealthCheck::create()->getIssues(), 'code'));
    }

    /** A runner that never ran is a warning with the cron command. */
    public function testRunnerNeverSeenIsWarning(): void
    {
        $this->setRunnerLastSeen(null);
        $issues = SchedulerHealthCheck::create()->getIssues();
        self::assertSame(['runner_never_seen'], array_column($issues, 'code'));
        self::assertSame(SchedulerHealthCheck::LEVEL_WARNING, $issues[0]['level']);
        self::assertStringContainsString('tasks:scheduler-run', (string) $issues[0]['command']);
    }

    /** A runner last seen longer ago than the limit is reported as error. */
    public function testStaleRunnerIsError(): void
    {
        $this->setRunnerLastSeen('-8 minutes');
        $issues = SchedulerHealthCheck::create()->getIssues();
        self::assertSame(['runner_stale'], array_column($issues, 'code'));
        self::assertStringContainsString('8', $issues[0]['message']);
    }

    /** Errors are listed before warnings. */
    public function testErrorsComeFirst(): void
    {
        $this->setRunnerLastSeen(null);
        SchedulerRunTask::config()->set('cli_user_email', null);
        self::assertSame(
            [SchedulerHealthCheck::LEVEL_ERROR, SchedulerHealthCheck::LEVEL_WARNING],
            array_column(SchedulerHealthCheck::create()->getIssues(), 'level')
        );
    }

    /** Each runner invocation records its heartbeat. */
    public function testRunnerRecordsHeartbeat(): void
    {
        $this->setRunnerLastSeen(null);
        JobRunnerService::create()->runDueJobs(new BufferedOutput());
        self::assertNotEmpty(SchedulerConfig::currentRecord()->RunnerLastSeenAt);
        self::assertSame([], SchedulerHealthCheck::create()->getIssues());
    }

    /**
     * @param string|null $relative Relative time like "-8 minutes", or null for "never".
     * @return void
     */
    private function setRunnerLastSeen(?string $relative): void
    {
        $config = SchedulerConfig::currentRecord();
        $config->RunnerLastSeenAt = $relative === null ? null : date('Y-m-d H:i:s', strtotime($relative));
        $config->write();
    }
}
