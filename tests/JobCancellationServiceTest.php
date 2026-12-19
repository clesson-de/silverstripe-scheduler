<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Services\JobCancellationService;
use Clesson\Silverstripe\Scheduler\Services\JobRunnerService;
use ReflectionMethod;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\Tasks\CleanupTestDatabasesTask;
use Symfony\Component\Process\Process;

/**
 * Stops real processes started by JobRunnerService. `sake` is replaced by a script that only waits.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class JobCancellationServiceTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** Replaces `sake`. */
    private const string SAKE = __DIR__ . '/stubs/sleeping-sake.php';

    private ScheduledJob $job;

    /** Creates one enabled job that runs the waiting script. */
    protected function setUp(): void
    {
        parent::setUp();
        chmod(self::SAKE, 0755);
        JobRunnerService::config()->set('sake_binary', self::SAKE);
        $this->job = ScheduledJob::create();
        $this->job->TaskClass = CleanupTestDatabasesTask::class;
        $this->job->CronExpression = '*/5 * * * *';
        $this->job->Enabled = true;
        $this->job->ConfigID = SchedulerConfig::currentRecord()->ID;
        $this->job->write();
    }

    /** The process is gone, the job is released and the run is no failure. */
    public function testCancelStopsProcess(): void
    {
        $run = JobRunnerService::create()->dispatchJobDetached($this->job);
        $this->waitForProcess($run);

        self::assertTrue(JobCancellationService::create()->cancel($this->job));

        self::assertFalse($this->hasProcess($run));
        self::assertSame(JobStatus::CANCELLED, ScheduledJobRun::get()->byID($run->ID)->Status);
        $job = ScheduledJob::get()->byID($this->job->ID);
        self::assertNull($job->RunningSince);
        self::assertSame(JobStatus::CANCELLED, $job->LastStatus);
        self::assertSame((string) $run->StartedAt, (string) $job->LastRunAt);
        self::assertSame(0, (int) $job->ConsecutiveFailures);
    }

    /** Other runs are left alone, also when their ID starts with the same digits. */
    public function testCancelIgnoresOtherRuns(): void
    {
        $run = JobRunnerService::create()->dispatchJobDetached($this->job);
        $other = new Process([self::SAKE, 'tasks:scheduled-job-execute', '--jobID=' . $this->job->ID, '--runID=' . $run->ID . '0']);
        $other->start();
        $this->waitForProcess($run);

        self::assertTrue(JobCancellationService::create()->cancel($this->job));
        self::assertTrue($other->isRunning());
        $other->stop(0);
    }

    /** Without a process the job stays locked, because its task may be running where it cannot be seen. */
    public function testCancelWithoutProcessIsRefused(): void
    {
        $run = ScheduledJobRun::create(['JobID' => $this->job->ID, 'Status' => JobStatus::RUNNING]);
        $run->write();
        self::assertFalse(JobCancellationService::create()->cancel($this->job));
        self::assertSame(JobStatus::RUNNING, ScheduledJobRun::get()->byID($run->ID)->Status);
    }

    /** A `sake` known only by name could belong to another website. */
    public function testRelativeSakeHasNoSignature(): void
    {
        JobRunnerService::config()->set('sake_binary', 'sake');
        self::assertNull(JobRunnerService::create()->getProcessSignature(1, 2));
    }

    /**
     * @param ScheduledJobRun $run
     * @return void
     */
    private function waitForProcess(ScheduledJobRun $run): void
    {
        for ($i = 0; $i < 50 && !$this->hasProcess($run); $i++) {
            usleep(100000);
        }
        self::assertTrue($this->hasProcess($run));
    }

    /**
     * Asks the service, because `ps` is not available everywhere.
     *
     * @param ScheduledJobRun $run
     * @return bool
     */
    private function hasProcess(ScheduledJobRun $run): bool
    {
        $find = new ReflectionMethod(JobCancellationService::class, 'findProcessIds');
        return $find->invoke(JobCancellationService::create(), $this->job, $run) !== [];
    }
}
