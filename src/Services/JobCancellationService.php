<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symfony\Component\Process\Process;

/**
 * Stops a running job on request. The processes are found by their exact
 * command line, so a recycled process ID or another website on the same
 * server can never be hit.
 *
 * A cancelled run is no failure: it neither counts towards the automatic
 * deactivation nor sends an email.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class JobCancellationService
{
    use Injectable;

    /** Checks whether the processes are gone before they are killed the hard way. */
    private const int STOP_ATTEMPTS = 20;

    /** Pause between two checks in microseconds. */
    private const int STOP_INTERVAL_US = 100000;

    /** Seconds the system commands may take. */
    private const int COMMAND_TIMEOUT = 5;

    /**
     * Stops the current run of a job.
     *
     * @param ScheduledJob $job
     * @return bool False when no process was found or it could not be stopped. The job then stays locked,
     *              because its task may still be working.
     */
    public function cancel(ScheduledJob $job): bool
    {
        $run = $this->findCurrentRun($job);
        if (!$run || !$this->findProcessIds($job, $run)) {
            return false;
        }

        // Mark the run first: the runner books every run it finds unfinished as failed.
        $run->Status = JobStatus::CANCELLED;
        $run->FinishedAt = DBDatetime::now()->getValue();
        $run->DurationMs = $this->getDurationMs($run);
        $run->write();

        if (!$this->stopProcesses($job, $run)) {
            $run->Status = JobStatus::RUNNING;
            $run->FinishedAt = null;
            $run->DurationMs = 0;
            $run->write();
            return false;
        }

        $this->finaliseJob((int) $job->ID, (int) $run->ID);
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
     * Releases the job, unless the task finished by itself just before it was stopped.
     *
     * @param int $jobId
     * @param int $runId
     * @return void
     */
    private function finaliseJob(int $jobId, int $runId): void
    {
        /** @var ScheduledJob|null $job */
        $job = ScheduledJob::get()->byID($jobId);
        /** @var ScheduledJobRun|null $run */
        $run = ScheduledJobRun::get()->byID($runId);
        if (!$job || !$run || $run->Status !== JobStatus::CANCELLED) {
            return;
        }
        $job->LastRunAt = $run->StartedAt;
        $job->LastStatus = JobStatus::CANCELLED;
        $job->LastMessage = '';
        $job->LastDurationMs = (int) $run->DurationMs;
        $job->RunningSince = null;
        $job->write();
    }

    /**
     * Asks the processes to stop and kills them if they do not.
     *
     * @param ScheduledJob $job
     * @param ScheduledJobRun $run
     * @return bool Whether all processes are gone.
     */
    private function stopProcesses(ScheduledJob $job, ScheduledJobRun $run): bool
    {
        foreach (['TERM', 'KILL'] as $signal) {
            $this->signalProcesses($this->findProcessIds($job, $run), $signal);
            for ($attempt = 0; $attempt < self::STOP_ATTEMPTS; $attempt++) {
                if (!$this->findProcessIds($job, $run)) {
                    return true;
                }
                usleep(self::STOP_INTERVAL_US);
            }
        }
        return false;
    }

    /**
     * @param int[] $processIds
     * @param string $signal
     * @return void
     */
    private function signalProcesses(array $processIds, string $signal): void
    {
        if ($processIds) {
            // "kill" is built into the shell, so it needs no program.
            $this->runCommand('kill -' . $signal . ' ' . implode(' ', $processIds));
        }
    }

    /**
     * Returns the processes that execute a run, including the shell around them.
     *
     * @param ScheduledJob $job
     * @param ScheduledJobRun $run
     * @return int[]
     */
    private function findProcessIds(ScheduledJob $job, ScheduledJobRun $run): array
    {
        $command = JobRunnerService::create()->getProcessSignature((int) $job->ID, (int) $run->ID);
        if ($command === null) {
            return [];
        }
        $pattern = '/^\s*(\d+)\s.*' . preg_quote($command, '/') . '(?!\d)/m';
        preg_match_all($pattern, $this->listProcesses(), $matches);
        return array_map(intval(...), $matches[1]);
    }

    /**
     * Returns one line per process: ID and command line. Linux offers them as files, so `ps` is only the fallback.
     *
     * @return string
     */
    private function listProcesses(): string
    {
        $lines = [];
        foreach (@glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            // The process may have ended since the directory was read.
            $command = (string) @file_get_contents($file);
            $lines[] = basename(dirname($file)) . ' ' . strtr($command, ["\0" => ' ', "\n" => ' ']);
        }
        return $lines ? implode("\n", $lines) : $this->runCommand('ps -A -ww -o pid= -o args=');
    }

    /**
     * @param string $command
     * @return string Output, empty when the command is not available.
     */
    private function runCommand(string $command): string
    {
        try {
            $path = 'PATH="${PATH:+$PATH:}' . JobRunnerService::FALLBACK_PATH . '"; export PATH; ';
            $process = Process::fromShellCommandline($path . $command);
            $process->setTimeout(self::COMMAND_TIMEOUT);
            $process->run();
            return $process->getOutput();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param ScheduledJobRun $run
     * @return int
     */
    private function getDurationMs(ScheduledJobRun $run): int
    {
        $started = strtotime((string) $run->StartedAt);
        return $started ? max(0, DBDatetime::now()->getTimestamp() - $started) * 1000 : 0;
    }
}
