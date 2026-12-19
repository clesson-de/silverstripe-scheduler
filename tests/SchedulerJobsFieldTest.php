<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Services\JobCancellationService;
use Clesson\Silverstripe\Scheduler\Services\JobRunnerService;
use Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Dev\Tasks\CleanupTestDatabasesTask;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\SecurityToken;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Covers the JSON endpoints of SchedulerJobsField, the running lock and the
 * finalisation of runs that fail before their task starts.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class SchedulerJobsFieldTest extends FunctionalTest
{
    protected $usesDatabase = true;

    /** Base URL of the field inside the Scheduler admin. */
    private const string FIELD_URL = 'admin/scheduler/EditForm/field/Jobs/';

    /** @var ScheduledJob[] */
    private array $jobs = [];

    /** Creates two jobs and logs in as administrator. */
    protected function setUp(): void
    {
        parent::setUp();
        SecurityToken::enable();
        $this->logInWithPermission('ADMIN');
        $config = SchedulerConfig::currentRecord();
        foreach (['First', 'Second'] as $sort => $description) {
            $job = ScheduledJob::create();
            $job->TaskClass = CleanupTestDatabasesTask::class;
            $job->CronExpression = '*/5 * * * *';
            $job->Description = $description;
            $job->Sort = $sort + 1;
            $job->ConfigID = $config->ID;
            $job->write();
            $this->jobs[] = $job;
        }
    }

    /** The state lists the jobs in order with a plain-language schedule. */
    public function testStateListsJobs(): void
    {
        $state = $this->getJson(self::FIELD_URL . 'state');
        self::assertFalse($state['running']);
        self::assertSame([$this->jobs[0]->ID, $this->jobs[1]->ID], array_column($state['jobs'], 'id'));
        self::assertSame('First', $state['jobs'][0]['description']);
        self::assertNotSame('*/5 * * * *', $state['jobs'][0]['schedule']);
        self::assertStringEndsWith('item/' . $this->jobs[0]->ID . '/edit', $state['jobs'][0]['editUrl']);
    }

    /** The state carries the setup health issues for the alert box. */
    public function testStateContainsHealthIssues(): void
    {
        ScheduledJobExecuteTask::config()->set('cli_user_email', null);
        $state = $this->getJson(self::FIELD_URL . 'state');
        self::assertStringContainsString('hint-field--danger', $state['healthHtml']);
        self::assertStringContainsString('cli_user_email', $state['healthHtml']);
    }

    /** Write actions require a valid security token. */
    public function testWriteActionsRequireToken(): void
    {
        $response = $this->post(self::FIELD_URL . 'delete/' . $this->jobs[0]->ID, []);
        self::assertSame(400, $response->getStatusCode());
        self::assertNotNull(ScheduledJob::get()->byID($this->jobs[0]->ID));
    }

    /** Sorting stores the new order. */
    public function testSortStoresOrder(): void
    {
        $response = $this->post(self::FIELD_URL . 'sort', $this->withToken([
            'ids' => [$this->jobs[1]->ID, $this->jobs[0]->ID],
        ]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, (int) ScheduledJob::get()->byID($this->jobs[1]->ID)->Sort);
        self::assertSame(2, (int) ScheduledJob::get()->byID($this->jobs[0]->ID)->Sort);
    }

    /** Sorting and deleting are refused while a job runs. */
    public function testLockedWhileRunning(): void
    {
        $this->jobs[0]->RunningSince = DBDatetime::now()->getValue();
        $this->jobs[0]->write();

        $state = $this->getJson(self::FIELD_URL . 'state');
        self::assertTrue($state['running']);

        $sort = $this->post(self::FIELD_URL . 'sort', $this->withToken(['ids' => [$this->jobs[1]->ID, $this->jobs[0]->ID]]));
        self::assertSame(409, $sort->getStatusCode());
        $delete = $this->post(self::FIELD_URL . 'delete/' . $this->jobs[1]->ID, $this->withToken([]));
        self::assertSame(409, $delete->getStatusCode());
        self::assertNotNull(ScheduledJob::get()->byID($this->jobs[1]->ID));
    }

    /** A RunningSince lock older than the maximum runtime does not block the CMS. */
    public function testStaleLockIsIgnored(): void
    {
        $this->jobs[0]->MaxRuntimeSeconds = 60;
        $this->jobs[0]->RunningSince = date('Y-m-d H:i:s', time() - 3600);
        $this->jobs[0]->write();
        self::assertFalse($this->getJson(self::FIELD_URL . 'state')['running']);
    }

    /** The button in the list starts the job. Silverstripe blocks some action names, so this goes through the URL. */
    public function testStartCreatesRun(): void
    {
        JobRunnerService::config()->set('sake_binary', __DIR__ . '/stubs/sleeping-sake.php');
        $job = $this->jobs[0];
        $response = $this->post(self::FIELD_URL . 'start/' . $job->ID, $this->withToken([]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(1, ScheduledJobRun::get()->filter('JobID', $job->ID)->count());
        self::assertTrue($this->getJson(self::FIELD_URL . 'state')['jobs'][0]['running']);
        self::assertTrue(JobCancellationService::create()->cancel(ScheduledJob::get()->byID($job->ID)));
    }

    /**
     * A background process that dies before it reports a result becomes a failed run with its output. Uses the real
     * `sake`, which does not find the job, because it exists in the test database only.
     */
    public function testCrashedStartIsReportedOnce(): void
    {
        $job = $this->jobs[0];
        $this->post(self::FIELD_URL . 'start/' . $job->ID, $this->withToken([]));
        $run = ScheduledJobRun::get()->filter('JobID', $job->ID)->first();
        for ($i = 0; $i < 60 && ($state = $this->getJson(self::FIELD_URL . 'state'))['running']; $i++) {
            usleep(500000);
        }

        self::assertFalse($state['running']);
        self::assertSame(JobStatus::FAILURE, $state['jobs'][0]['lastStatus']);
        self::assertStringContainsString('exit code', $state['jobs'][0]['lastMessage']);
        self::assertGreaterThan(100, strlen((string) $state['jobs'][0]['lastMessage']));
        self::assertNotNull($state['jobs'][0]['lastRunAt']);
        $this->getJson(self::FIELD_URL . 'state');
        self::assertSame(1, (int) ScheduledJob::get()->byID($job->ID)->ConsecutiveFailures);
        self::assertSame(JobStatus::FAILURE, ScheduledJobRun::get()->byID($run->ID)->Status);
    }

    /** Some web servers have no usable PATH. PHP and `sake` are started nevertheless, and the real exit code arrives. */
    public function testStartWorksWithoutPath(): void
    {
        $path = (string) getenv('PATH');
        putenv('PATH=/nonexistent');
        try {
            $this->post(self::FIELD_URL . 'start/' . $this->jobs[0]->ID, $this->withToken([]));
        } finally {
            putenv('PATH=' . $path);
        }
        for ($i = 0; $i < 60 && $this->getJson(self::FIELD_URL . 'state')['running']; $i++) {
            usleep(500000);
        }
        $run = ScheduledJobRun::get()->filter('JobID', $this->jobs[0]->ID)->first();
        self::assertStringNotContainsString('not found\n', (string) $run->ErrorOutput);
        self::assertStringNotContainsString('nohup', (string) $run->ErrorOutput);
        self::assertStringNotContainsString('exit code 127', (string) $run->ErrorOutput);
        self::assertGreaterThan(0, (int) $run->ExitCode);
    }

    /** Stopping is refused when no process is found, and needs a security token. */
    public function testCancelWithoutProcessIsRefused(): void
    {
        $job = $this->jobs[0];
        $job->RunningSince = DBDatetime::now()->getValue();
        $job->write();
        self::assertSame(400, $this->post(self::FIELD_URL . 'cancel/' . $job->ID, [])->getStatusCode());
        $response = $this->post(self::FIELD_URL . 'cancel/' . $job->ID, $this->withToken([]));
        self::assertSame(409, $response->getStatusCode());
        self::assertTrue($this->getJson(self::FIELD_URL . 'state')['running']);
    }

    /** A run that hung until the runner released it still counts as the last run. */
    public function testStaleRunUpdatesLastRun(): void
    {
        $started = date('Y-m-d H:i:s', time() - 3600);
        $job = $this->jobs[0];
        $job->Enabled = false;
        $job->RunningSince = $started;
        $job->write();
        ScheduledJobRun::create(['JobID' => $job->ID, 'Status' => JobStatus::RUNNING, 'StartedAt' => $started])->write();

        JobRunnerService::create()->runDueJobs(new BufferedOutput());

        $job = ScheduledJob::get()->byID($job->ID);
        self::assertSame(JobStatus::TIMEOUT, $job->LastStatus);
        self::assertSame($started, (string) $job->LastRunAt);
    }

    /** Deleting removes the job when nothing runs. */
    public function testDeleteRemovesJob(): void
    {
        $response = $this->post(self::FIELD_URL . 'delete/' . $this->jobs[0]->ID, $this->withToken([]));
        self::assertSame(200, $response->getStatusCode());
        self::assertNull(ScheduledJob::get()->byID($this->jobs[0]->ID));
    }

    /** Re-enabling an automatically disabled job switches it on and resets the counter. */
    public function testEnableResetsAutoDisabledJob(): void
    {
        $job = $this->jobs[0];
        $job->Enabled = false;
        $job->ConsecutiveFailures = 5;
        $job->AutoDisabledAt = DBDatetime::now()->getValue();
        $job->write();

        $state = $this->getJson(self::FIELD_URL . 'state');
        self::assertNotNull($state['jobs'][0]['autoDisabledAt']);

        $response = $this->post(self::FIELD_URL . 'enable/' . $job->ID, $this->withToken([]));
        self::assertSame(200, $response->getStatusCode());
        $job = ScheduledJob::get()->byID($job->ID);
        self::assertTrue((bool) $job->Enabled);
        self::assertSame(0, (int) $job->ConsecutiveFailures);
        self::assertFalse($job->isAutoDisabled());
    }

    /** A run that cannot start (no CLI user) is finalised as failed instead of staying "running". */
    public function testRunFailingBeforeStartIsFinalised(): void
    {
        ScheduledJobExecuteTask::config()->set('cli_user_email', null);
        $job = $this->jobs[0];
        $run = ScheduledJobRun::create();
        $run->JobID = $job->ID;
        $run->Status = JobStatus::RUNNING;
        $run->StartedAt = DBDatetime::now()->getValue();
        $run->write();
        $job->RunningSince = DBDatetime::now()->getValue();
        $job->write();

        $task = ScheduledJobExecuteTask::create();
        $input = new ArrayInput(
            ['--jobID' => (string) $job->ID, '--runID' => (string) $run->ID],
            new InputDefinition($task->getOptions())
        );
        $task->run($input, new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: new BufferedOutput()));

        $job = ScheduledJob::get()->byID($job->ID);
        self::assertNull($job->RunningSince);
        self::assertSame(JobStatus::FAILURE, $job->LastStatus);
        self::assertStringContainsString('cli_user_email', (string) $job->LastMessage);
        self::assertSame(JobStatus::FAILURE, ScheduledJobRun::get()->byID($run->ID)->Status);
        self::assertSame(1, (int) $job->ConsecutiveFailures);
    }

    /**
     * @param string $url
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $response = $this->get($url);
        self::assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withToken(array $data): array
    {
        $token = SecurityToken::inst();
        return $data + [$token->getName() => $token->getValue()];
    }
}
