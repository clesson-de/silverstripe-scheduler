<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Services\JobOutcomeService;
use Clesson\Silverstripe\Scheduler\Services\SchedulerHealthCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Control\Email\Email;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\Tasks\CleanupTestDatabasesTask;
use SilverStripe\Security\Member;

/**
 * Covers the failure counter, the automatic deactivation and the
 * notifications booked by JobOutcomeService.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class JobOutcomeServiceTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** Failure limit used by these tests. */
    private const int LIMIT = 3;

    /** Email of the member notified about failures. */
    private const string NOTIFY_EMAIL = 'ops@example.com';

    /** Sender configured as admin_email. */
    private const string ADMIN_EMAIL = 'admin@example.com';

    private ScheduledJob $job;

    /** Creates one enabled job and a member to notify. */
    protected function setUp(): void
    {
        parent::setUp();
        ScheduledJob::config()->set('max_consecutive_failures', self::LIMIT);
        $config = SchedulerConfig::currentRecord();
        $member = Member::create(['Email' => self::NOTIFY_EMAIL, 'FirstName' => 'Ops']);
        $member->write();
        $config->NotifyMembers()->add($member);

        $this->job = ScheduledJob::create();
        $this->job->TaskClass = CleanupTestDatabasesTask::class;
        $this->job->CronExpression = '*/5 * * * *';
        $this->job->ConfigID = $config->ID;
        $this->job->write();
    }

    /** Failures below the limit are counted, the job stays enabled. */
    public function testFailuresAreCounted(): void
    {
        $this->recordFailures(2);
        $job = $this->reload();
        self::assertSame(2, (int) $job->ConsecutiveFailures);
        self::assertTrue((bool) $job->Enabled);
        self::assertFalse($job->isAutoDisabled());
    }

    /** A success resets the counter. */
    public function testSuccessResetsCounter(): void
    {
        $this->recordFailures(2);
        JobOutcomeService::create()->record($this->reload(), JobStatus::SUCCESS);
        self::assertSame(0, (int) $this->reload()->ConsecutiveFailures);
    }

    /** Reaching the limit disables the job and notes it in the run. */
    public function testLimitDisablesJob(): void
    {
        $this->recordFailures(self::LIMIT - 1);
        $run = $this->createRun();
        JobOutcomeService::create()->record($this->reload(), JobStatus::TIMEOUT, $run);

        $job = $this->reload();
        self::assertFalse((bool) $job->Enabled);
        self::assertTrue($job->isAutoDisabled());
        self::assertNotEmpty($job->AutoDisabledAt);
        self::assertStringContainsString((string) self::LIMIT, (string) ScheduledJobRun::get()->byID($run->ID)->ErrorOutput);
    }

    /** A limit of 0 never disables a job. */
    public function testZeroMeansNoLimit(): void
    {
        ScheduledJob::config()->set('max_consecutive_failures', 0);
        $this->recordFailures(self::LIMIT * 2);
        self::assertTrue((bool) $this->reload()->Enabled);
    }

    /** Enabling the job again resets counter and marker. */
    public function testReEnablingResetsState(): void
    {
        $this->recordFailures(self::LIMIT);
        $job = $this->reload();
        $job->Enabled = true;
        $job->write();

        $job = $this->reload();
        self::assertSame(0, (int) $job->ConsecutiveFailures);
        self::assertEmpty($job->AutoDisabledAt);
    }

    /** Members get a mail for the first failure and for the deactivation, not in between. */
    public function testNotifiesFirstFailureAndDeactivation(): void
    {
        $this->recordFailures(1);
        self::assertEmailSent(self::NOTIFY_EMAIL, null, '/failed/');
        $this->clearEmails();

        $this->recordFailures(self::LIMIT - 2);
        self::assertNull($this->findEmail(self::NOTIFY_EMAIL));

        $this->recordFailures(1);
        self::assertEmailSent(self::NOTIFY_EMAIL, null, '/disabled automatically/');
    }

    /**
     * The mail is sent from admin_email, which may be an address or a map of address and name.
     *
     * @param string|array<string, string> $adminEmail
     * @return void
     */
    #[DataProvider('provideAdminEmails')]
    public function testSendsFromAdminEmail(string|array $adminEmail): void
    {
        Email::config()->set('admin_email', $adminEmail);
        $this->recordFailures(1);
        self::assertEmailSent(self::NOTIFY_EMAIL, self::ADMIN_EMAIL, '/failed/');
    }

    /**
     * @return array<string, array{string|array<string, string>}>
     */
    public static function provideAdminEmails(): array
    {
        return [
            'address' => [self::ADMIN_EMAIL],
            'address with name' => [[self::ADMIN_EMAIL => 'Example']],
        ];
    }

    /** The template shows the error output and escapes it. */
    public function testMailShowsErrorOutput(): void
    {
        $this->job->LastStatus = JobStatus::FAILURE;
        $this->job->LastMessage = 'Error in <module>';
        $this->job->write();
        $this->recordFailures(1);
        $html = (string) $this->findEmail(self::NOTIFY_EMAIL)['HtmlContent'];
        self::assertStringContainsString('<strong>' . $this->job->getTitle() . '</strong>', $html);
        self::assertStringContainsString('Error in &lt;module&gt;', $html);
    }

    /** Failing test runs of a disabled job send no mail. */
    public function testDisabledJobSendsNoMail(): void
    {
        $this->job->Enabled = false;
        $this->job->write();
        $this->recordFailures(1);
        self::assertNull($this->findEmail(self::NOTIFY_EMAIL));
        self::assertFalse($this->reload()->isAutoDisabled());
    }

    /** The health check lists automatically disabled jobs. */
    public function testHealthCheckReportsAutoDisabledJobs(): void
    {
        $this->recordFailures(self::LIMIT);
        $codes = array_column(SchedulerHealthCheck::create()->getIssues(), 'code');
        self::assertContains('jobs_auto_disabled', $codes);
    }

    /**
     * Books the given number of failed runs.
     *
     * @param int $times
     * @return void
     */
    private function recordFailures(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            JobOutcomeService::create()->record($this->reload(), JobStatus::FAILURE);
        }
    }

    /**
     * @return ScheduledJobRun
     */
    private function createRun(): ScheduledJobRun
    {
        $run = ScheduledJobRun::create();
        $run->JobID = $this->job->ID;
        $run->Status = JobStatus::FAILURE;
        $run->write();
        return $run;
    }

    /**
     * @return ScheduledJob
     */
    private function reload(): ScheduledJob
    {
        return ScheduledJob::get()->byID($this->job->ID);
    }
}
