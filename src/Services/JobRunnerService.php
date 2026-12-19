<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Orchestrates the periodic run of all due ScheduledJobs.
 *
 * Each job is executed in an isolated subprocess (`sake tasks:scheduled-job-execute`)
 * so that a failing or hanging job cannot block subsequent jobs.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class JobRunnerService
{
    use Configurable;
    use Injectable;

    /**
     * @config
     */
    private static int $default_subprocess_timeout = 900;

    /**
     * @config
     */
    private static string $sake_binary = '';

    /**
     * PHP command line binary for `sake`. Empty: the one that belongs to the running PHP version.
     *
     * @config
     */
    private static string $php_binary = '';

    /** Where programs are looked for in addition to the PATH, which is often incomplete below a web server. */
    public const string FALLBACK_PATH = '/usr/local/bin:/usr/bin:/bin';

    /**
     * Executes all jobs that are due at the current moment.
     *
     * @param OutputInterface $output
     * @return void
     */
    public function runDueJobs(OutputInterface $output): void
    {
        // Heartbeat for the CMS health check: the cron reached the runner,
        // even if another runner still holds the lock.
        SchedulerConfig::currentRecord()->markRunnerSeen();

        $globalLock = $this->acquireGlobalLock();
        if ($globalLock === null) {
            $output->writeln('<comment>Another scheduler runner is already active — skipping.</comment>');
            return;
        }

        try {
            $now = new \DateTimeImmutable();

            /** @var ScheduledJob $job */
            foreach (ScheduledJob::get() as $job) {
                try {
                    $this->processJob($job, $now, $output);
                } catch (\Throwable $e) {
                    $output->writeln(sprintf(
                        '<error>Failed to process job "%s" (%d): %s</error>',
                        $job->Title, (int) $job->ID, $e->getMessage()
                    ));
                }
            }
        } finally {
            $this->releaseGlobalLock($globalLock);
        }
    }

    /**
     * Handles a single job: staleness check, due check, subprocess dispatch.
     *
     * @param ScheduledJob $job
     * @param \DateTimeInterface $now
     * @param OutputInterface $output
     * @return void
     */
    private function processJob(ScheduledJob $job, \DateTimeInterface $now, OutputInterface $output): void
    {
        if ($job->RunningSince && DetachedRunMonitor::create()->finaliseCrashedRun($job)) {
            return;
        }

        // Release stuck locks whose runtime has exceeded the configured maximum.
        if ($job->RunningSince) {
            $runningSince = new \DateTimeImmutable((string) $job->RunningSince);
            $maxSeconds = ((int) $job->MaxRuntimeSeconds) > 0
                ? (int) $job->MaxRuntimeSeconds
                : static::config()->get('default_subprocess_timeout');

            if (($now->getTimestamp() - $runningSince->getTimestamp()) > $maxSeconds) {
                $output->writeln(sprintf(
                    '<comment>Job "%s" appears stuck (running since %s) — releasing lock.</comment>',
                    $job->Title, (string) $job->RunningSince
                ));
                $this->finalizeStaleRun($job);
            } else {
                // Still legitimately running from a previous invocation.
                return;
            }
        }

        if (!$job->isDue($now)) {
            return;
        }

        $this->dispatchJob($job, $output);
    }

    /**
     * Starts a subprocess for the given job and records the outcome.
     *
     * @param ScheduledJob $job
     * @param OutputInterface $output
     * @return void
     */
    public function dispatchJob(ScheduledJob $job, OutputInterface $output): void
    {
        $run = ScheduledJobRun::create();
        $run->JobID = (int) $job->ID;
        $run->ConfigID = (int) $job->ConfigID;
        $run->Status = JobStatus::RUNNING;
        $run->StartedAt = DBDatetime::now()->getValue();
        $run->write();

        $job->RunningSince = DBDatetime::now()->getValue();
        $job->write();

        $timeout = ((int) $job->MaxRuntimeSeconds) > 0
            ? (int) $job->MaxRuntimeSeconds
            : (int) static::config()->get('default_subprocess_timeout');

        $command = $this->buildSubprocessCommand($job, (int) $run->ID);
        $output->writeln(sprintf('Dispatching "%s" (job #%d) — %s', $job->Title, (int) $job->ID, $command));

        $process = Process::fromShellCommandline($command, Director::baseFolder());
        $process->setTimeout($timeout);

        $started = microtime(true);
        $status = JobStatus::FAILURE;
        $exitCode = -1;
        $stdout = '';
        $stderr = '';

        try {
            $process->run();
            $exitCode = (int) $process->getExitCode();
            $stdout = $process->getOutput();
            $stderr = $process->getErrorOutput();
            $status = $exitCode === 0 ? JobStatus::SUCCESS : JobStatus::FAILURE;
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException $e) {
            $status = JobStatus::TIMEOUT;
            $stderr = $e->getMessage();
            try {
                $process->stop(3, SIGKILL);
            } catch (\Throwable) {
                // ignore
            }
        } catch (\Throwable $e) {
            $status = JobStatus::FAILURE;
            $stderr = $e->getMessage();
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);

        // The executor finalises the run and books the outcome itself. Only
        // when it could not (crash, timeout) does the runner take over, so
        // that every run is counted exactly once.
        /** @var ScheduledJobRun|null $finalised */
        $finalised = ScheduledJobRun::get()->byID((int) $run->ID);
        if ($finalised && $finalised->Status !== JobStatus::RUNNING) {
            $output->writeln(sprintf('  → %s (exit %d, %d ms)', $finalised->Status, $exitCode, $durationMs));
            return;
        }
        $job = ScheduledJob::get()->byID((int) $job->ID) ?? $job;

        $run->Status = $status;
        $run->FinishedAt = DBDatetime::now()->getValue();
        $run->DurationMs = $durationMs;
        $run->ExitCode = $exitCode;
        $run->Output = $this->truncate($stdout, 60000);
        $run->ErrorOutput = $this->truncate($stderr, 20000);
        $run->write();

        $job->LastRunAt = $run->StartedAt;
        $job->LastStatus = $status;
        $job->LastMessage = $this->truncate(trim($stderr ?: $stdout), 2000);
        $job->LastDurationMs = $durationMs;
        $job->RunningSince = null;
        $job->write();

        JobOutcomeService::create()->record($job, $status, $run);

        $output->writeln(sprintf(
            '  → %s (exit %d, %d ms)',
            $status, $exitCode, $durationMs
        ));
    }

    /**
     * Launches the job as a detached background process and returns immediately.
     *
     * The executor subprocess is responsible for updating the ScheduledJobRun
     * record when it finishes. Suitable for "Run now" from the CMS where the
     * HTTP request must not block for the full job duration.
     *
     * @param ScheduledJob $job
     * @return ScheduledJobRun The pre-created run record (status RUNNING).
     */
    public function dispatchJobDetached(ScheduledJob $job): ScheduledJobRun
    {
        $run = ScheduledJobRun::create();
        $run->JobID = (int) $job->ID;
        $run->ConfigID = (int) $job->ConfigID;
        $run->Status = JobStatus::RUNNING;
        $run->StartedAt = DBDatetime::now()->getValue();
        $run->write();

        $job->RunningSince = DBDatetime::now()->getValue();
        $job->write();

        $logFile = DetachedRunMonitor::create()->getLogFile((int) $job->ID, (int) $run->ID);

        // Ignoring HUP + trailing "&" fully detaches the child so the PHP-FPM worker
        // can return immediately. Only shell built-ins are used, because hosting
        // environments may lack programs like nohup. Output is redirected to a log file to keep
        // stdout/stderr from being tied to the parent process. The exit code at
        // its end tells DetachedRunMonitor that the process is gone.
        $command = sprintf(
            '(trap "" HUP; PATH="${PATH:+$PATH:}%s"; export PATH; '
                . '%s tasks:scheduled-job-execute --jobID=%d --runID=%d; code=$?; echo; echo "%s $code") > %s 2>&1 &',
            self::FALLBACK_PATH,
            $this->getSakeCommand(),
            (int) $job->ID,
            (int) $run->ID,
            DetachedRunMonitor::EXIT_MARKER,
            escapeshellarg($logFile)
        );

        $process = Process::fromShellCommandline($command, Director::baseFolder());
        $process->setTimeout(10);
        $process->run();

        return $run;
    }

    /**
     * Returns the part of the command line that identifies the processes of one run.
     *
     * @param int $jobId
     * @param int $runId
     * @return string|null Null when `sake` is only known by name, because another website could use the same IDs.
     */
    public function getProcessSignature(int $jobId, int $runId): ?string
    {
        $sake = $this->resolveSakeBinary();
        return str_starts_with($sake, '/')
            ? sprintf('%s tasks:scheduled-job-execute --jobID=%d --runID=%d', $sake, $jobId, $runId)
            : null;
    }

    /**
     * Marks a stuck job's last run as TIMEOUT and clears the RunningSince lock.
     *
     * @param ScheduledJob $job
     * @return void
     */
    private function finalizeStaleRun(ScheduledJob $job): void
    {
        $lastRun = ScheduledJobRun::get()
            ->filter(['JobID' => (int) $job->ID, 'Status' => JobStatus::RUNNING])
            ->sort('Created DESC')
            ->first();

        if ($lastRun) {
            $lastRun->Status = JobStatus::TIMEOUT;
            $lastRun->FinishedAt = DBDatetime::now()->getValue();
            $lastRun->ErrorOutput = 'Runner detected stale RunningSince lock — job did not finish within its maximum runtime.';
            $lastRun->write();
            $job->LastRunAt = $lastRun->StartedAt;
        }

        $job->LastStatus = JobStatus::TIMEOUT;
        $job->RunningSince = null;
        $job->write();

        JobOutcomeService::create()->record($job, JobStatus::TIMEOUT, $lastRun);
    }

    /**
     * Builds the shell command that runs a single job in an isolated subprocess.
     *
     * @param ScheduledJob $job
     * @return string
     */
    private function buildSubprocessCommand(ScheduledJob $job, int $runId = 0): string
    {
        $runOpt = $runId > 0 ? ' --runID=' . $runId : '';
        return sprintf(
            '%s tasks:scheduled-job-execute --jobID=%d%s 2>&1',
            $this->getSakeCommand(),
            (int) $job->ID,
            $runOpt
        );
    }

    /**
     * Returns the escaped command that calls `sake`. Its first line asks for "php", which is another version or
     * missing when the web server starts it. So PHP is named explicitly, except for a configured `sake_binary`,
     * which may be any kind of script.
     *
     * @return string
     */
    private function getSakeCommand(): string
    {
        $sake = escapeshellcmd($this->resolveSakeBinary());
        $php = (string) static::config()->get('php_binary');
        if ($php === '' && (string) static::config()->get('sake_binary') === '' && str_starts_with($sake, '/')) {
            $php = (string) (new PhpExecutableFinder())->find(false);
        }
        return $php === '' ? $sake : escapeshellarg($php) . ' ' . $sake;
    }

    /**
     * Locates the sake binary either via config or auto-detection.
     *
     * @return string
     */
    private function resolveSakeBinary(): string
    {
        $configured = (string) static::config()->get('sake_binary');
        if ($configured !== '') {
            return $configured;
        }

        $candidate = Director::baseFolder() . '/vendor/bin/sake';
        if (is_executable($candidate)) {
            return $candidate;
        }
        return 'sake';
    }

    /**
     * Acquires an exclusive filesystem lock so that only one runner is active
     * at a time. Returns the file handle to release later, or null if the lock
     * could not be acquired.
     *
     * @return resource|null
     */
    private function acquireGlobalLock(): mixed
    {
        $tempDir = sys_get_temp_dir();
        $lockFile = $tempDir . '/silverstripe-scheduler-' . md5(Director::baseFolder()) . '.lock';

        $handle = @fopen($lockFile, 'c');
        if (!$handle) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /**
     * Releases the global runner lock.
     *
     * @param resource $handle
     * @return void
     */
    private function releaseGlobalLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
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
