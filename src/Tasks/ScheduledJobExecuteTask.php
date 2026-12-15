<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tasks;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Services\JobOutcomeService;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Executor task that runs one ScheduledJob's referenced BuildTask.
 *
 * Called by JobRunnerService as a subprocess, so any failure/timeout of the
 * inner task is fully isolated from the master runner and other jobs.
 *
 * Usage: sake tasks:scheduled-job-execute --jobID=42
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tasks
 */
class ScheduledJobExecuteTask extends BuildTask
{
    /**
     * @inheritdoc
     */
    protected static string $commandName = 'scheduled-job-execute';

    /**
     * @config
     */
    private static ?string $cli_user_email = null;

    /**
     * @inheritdoc
     */
    protected string $title = 'Scheduler — execute single job';

    /**
     * @inheritdoc
     */
    protected static string $description = 'Executes the inner BuildTask of a single ScheduledJob. Called by the runner as a subprocess.';

    /**
     * @inheritdoc
     */
    public function getOptions(): array
    {
        return [
            new InputOption('jobID', null, InputOption::VALUE_REQUIRED, 'ID of the ScheduledJob to execute.'),
            new InputOption('runID', null, InputOption::VALUE_OPTIONAL, 'Optional ID of an existing ScheduledJobRun record to finalise.'),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $jobId = (int) ($input->getOption('jobID') ?? 0);
        if (!$jobId) {
            $output->writeln('<error>Missing jobID parameter.</error>');
            return Command::FAILURE;
        }

        /** @var ScheduledJob|null $job */
        $job = ScheduledJob::get()->byID($jobId);
        if (!$job) {
            $output->writeln("<error>ScheduledJob #{$jobId} not found.</error>");
            return Command::FAILURE;
        }

        // Optional pre-created run record we should finalise ourselves. Used
        // when the parent dispatched us as a detached background process.
        $runId = (int) ($input->getOption('runID') ?? 0);
        $run = $runId > 0 ? ScheduledJobRun::get()->byID($runId) : null;

        if (php_sapi_name() === 'cli') {
            $email = static::config()->get('cli_user_email');
            if (!$email) {
                return $this->failBeforeStart(
                    $job,
                    $run,
                    $output,
                    'cli_user_email is not configured on ' . static::class . '. Cannot run task via CLI without a user context.'
                );
            }
            $member = Member::get()->find('Email', $email);
            if (!$member) {
                return $this->failBeforeStart($job, $run, $output, "No member found for email '{$email}'. Cannot run task via CLI.");
            }
            Security::setCurrentUser($member);
        }

        $taskClass = (string) $job->TaskClass;
        if (!$taskClass || !is_subclass_of($taskClass, BuildTask::class)) {
            return $this->failBeforeStart($job, $run, $output, "Job #{$jobId} has no valid TaskClass ('{$taskClass}').");
        }

        $output->writeln("Executing {$taskClass} for job #{$jobId} ({$job->Title})");

        // Propagate our cli_user_email into the child task's config so that
        // tasks with the same `cli_user_email` pattern (e.g. GitHubSyncTask)
        // pick it up without needing their own configuration entry.
        if (isset($email) && $email && property_exists($taskClass, 'cli_user_email')) {
            Config::modify()->set($taskClass, 'cli_user_email', $email);
        }

        $capture = new BufferedOutput();
        $wrappedOutput = new PolyOutput(PolyOutput::FORMAT_ANSI, $output->getVerbosity(), false, $capture);
        $started = microtime(true);
        $exit = Command::FAILURE;
        $errorMessage = '';

        try {
            /** @var BuildTask $task */
            $task = Injector::inst()->create($taskClass);
            $result = $task->run($input, $wrappedOutput);
            $exit = ($result === null) ? Command::SUCCESS : (int) $result;
        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage() . "\n" . $e->getTraceAsString();
            $exit = Command::FAILURE;
        }

        $captured = $capture->fetch();
        // Mirror captured output to our own output stream so log files and
        // synchronous callers still see what happened.
        if ($captured !== '') {
            $output->write($captured);
        }
        if ($errorMessage !== '') {
            $output->writeln('<error>Task threw exception: ' . $errorMessage . '</error>');
        }

        if ($run) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $status = $exit === Command::SUCCESS ? JobStatus::SUCCESS : JobStatus::FAILURE;
            $run->Status = $status;
            $run->FinishedAt = DBDatetime::now()->getValue();
            $run->DurationMs = $durationMs;
            $run->ExitCode = $exit;
            $run->Output = $this->truncate($captured, 60000);
            $run->ErrorOutput = $this->truncate($errorMessage, 20000);
            $run->write();

            $job->LastRunAt = $run->StartedAt;
            $job->LastStatus = $status;
            $job->LastMessage = $this->truncate(trim($errorMessage ?: $captured), 2000);
            $job->LastDurationMs = $durationMs;
            $job->RunningSince = null;
            $job->write();

            JobOutcomeService::create()->record($job, $status, $run);
        }

        return $exit;
    }

    /**
     * Reports an error that prevents the inner task from starting and, when a
     * pre-created run exists, finalises it as failed so the job does not stay
     * locked as "running" forever.
     *
     * @param ScheduledJob $job
     * @param ScheduledJobRun|null $run
     * @param PolyOutput $output
     * @param string $message
     * @return int
     */
    private function failBeforeStart(ScheduledJob $job, ?ScheduledJobRun $run, PolyOutput $output, string $message): int
    {
        $output->writeln('<error>' . $message . '</error>');
        if (!$run) {
            return Command::FAILURE;
        }

        $run->Status = JobStatus::FAILURE;
        $run->FinishedAt = DBDatetime::now()->getValue();
        $run->ExitCode = Command::FAILURE;
        $run->ErrorOutput = $this->truncate($message, 20000);
        $run->write();

        $job->LastRunAt = $run->StartedAt;
        $job->LastStatus = JobStatus::FAILURE;
        $job->LastMessage = $this->truncate($message, 2000);
        $job->LastDurationMs = 0;
        $job->RunningSince = null;
        $job->write();

        JobOutcomeService::create()->record($job, JobStatus::FAILURE, $run);

        return Command::FAILURE;
    }

    /**
     * @param string $value
     * @param int $max
     * @return string
     */
    private function truncate(string $value, int $max): string
    {
        if (mb_strlen($value) <= $max) {
            return $value;
        }
        return mb_substr($value, 0, $max) . '…';
    }
}
