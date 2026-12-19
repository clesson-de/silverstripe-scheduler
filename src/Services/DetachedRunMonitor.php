<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Notices when the background process of a manual run died without reporting
 * a result, e.g. because the server started it with the wrong PHP version.
 * Otherwise the job would stay "running" until its maximum runtime.
 *
 * The shell around the process writes its exit code to the end of the log
 * file, so this needs no access to the process list.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class DetachedRunMonitor
{
    use Injectable;

    /** Starts the last line of the log file, followed by the exit code. */
    public const string EXIT_MARKER = '[scheduler-exit]';

    /** Characters of the output kept in the history. */
    private const int MAX_OUTPUT = 20000;

    /** Characters of the output shown in the job list. */
    private const int MAX_MESSAGE = 2000;

    /**
     * @param int $jobId
     * @param int $runId
     * @return string Path of the file that receives the output of a detached run.
     */
    public function getLogFile(int $jobId, int $runId): string
    {
        return sys_get_temp_dir() . '/silverstripe-scheduler-job-' . $jobId . '-' . $runId . '.log';
    }

    /**
     * Books the current run of a job as failed if its process has ended without a result.
     *
     * @param ScheduledJob $job
     * @return bool Whether a crashed run was found.
     */
    public function finaliseCrashedRun(ScheduledJob $job): bool
    {
        $run = $this->findCurrentRun($job);
        $result = $run ? $this->readResult($this->getLogFile((int) $job->ID, (int) $run->ID)) : null;
        if ($result === null) {
            return false;
        }
        // The process has ended, so a result it has written is visible now.
        $run = ScheduledJobRun::get()->byID((int) $run->ID);
        $claimed = $run?->Status === JobStatus::RUNNING && $this->claim($this->getLogFile((int) $job->ID, (int) $run->ID));
        if (!$claimed) {
            return false;
        }
        $this->bookFailure($job, $run, ...$result);
        return true;
    }

    /**
     * @param ScheduledJob $job
     * @return ScheduledJobRun|null
     */
    private function findCurrentRun(ScheduledJob $job): ?ScheduledJobRun
    {
        /** @var ScheduledJobRun|null $run */
        $run = ScheduledJobRun::get()
            ->filter(['JobID' => (int) $job->ID, 'Status' => JobStatus::RUNNING])
            ->sort(['ID' => 'DESC'])
            ->first();
        return $run;
    }

    /**
     * @param string $logFile
     * @return array{int, string}|null Exit code and output, null while the process is alive or unknown.
     */
    private function readResult(string $logFile): ?array
    {
        $log = is_readable($logFile) ? (string) file_get_contents($logFile) : '';
        $pattern = '/^(.*)' . preg_quote(self::EXIT_MARKER, '/') . ' (\d+)\s*$/s';
        return preg_match($pattern, $log, $match) ? [(int) $match[2], trim($match[1])] : null;
    }

    /**
     * Removes the log file. Only one of several simultaneous requests succeeds, so a crash is counted once.
     *
     * @param string $logFile
     * @return bool
     */
    private function claim(string $logFile): bool
    {
        return @unlink($logFile);
    }

    /**
     * @param ScheduledJob $job
     * @param ScheduledJobRun $run
     * @param int $exitCode
     * @param string $output
     * @return void
     */
    private function bookFailure(ScheduledJob $job, ScheduledJobRun $run, int $exitCode, string $output): void
    {
        $message = trim(_t(
            __CLASS__ . '.CRASHED',
            'The background process ended before the task was finished (exit code {code}).',
            ['code' => $exitCode]
        ) . "\n\n" . mb_scrub($output));

        $run->Status = JobStatus::FAILURE;
        $run->FinishedAt = DBDatetime::now()->getValue();
        $run->ExitCode = $exitCode;
        $run->ErrorOutput = mb_substr($message, 0, self::MAX_OUTPUT);
        $run->write();

        $job->LastRunAt = $run->StartedAt;
        $job->LastStatus = JobStatus::FAILURE;
        $job->LastMessage = mb_substr($message, 0, self::MAX_MESSAGE);
        $job->LastDurationMs = 0;
        $job->RunningSince = null;
        $job->write();

        JobOutcomeService::create()->record($job, JobStatus::FAILURE, $run);
    }
}
