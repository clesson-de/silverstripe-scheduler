<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Books the outcome of a finished run on its job: counts failures in a row,
 * disables the job once `ScheduledJob.max_consecutive_failures` is reached
 * and notifies the configured members.
 *
 * Members are emailed on the first failure of a series and once more when
 * the job is disabled, never for every single failure.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class JobOutcomeService
{
    use Injectable;

    /**
     * Records the final status of a run. Call it once per run, after the job's
     * LastStatus has been written.
     *
     * @param ScheduledJob $job
     * @param string $status One of the JobStatus constants.
     * @param ScheduledJobRun|null $run The finished run, to note a deactivation in the history.
     * @return void
     */
    public function record(ScheduledJob $job, string $status, ?ScheduledJobRun $run = null): void
    {
        if ($status === JobStatus::SUCCESS) {
            if ((int) $job->ConsecutiveFailures !== 0) {
                $job->ConsecutiveFailures = 0;
                $job->write();
            }
            return;
        }

        $failures = (int) $job->ConsecutiveFailures + 1;
        $limit = ScheduledJob::getMaxConsecutiveFailures();
        $wasEnabled = (bool) $job->Enabled;
        $disable = $wasEnabled && $limit > 0 && $failures >= $limit;

        $job->ConsecutiveFailures = $failures;
        if ($disable) {
            $job->Enabled = false;
            $job->AutoDisabledAt = DBDatetime::now()->getValue();
        }
        $job->write();

        if ($disable && $run) {
            $note = _t(
                __CLASS__ . '.RUN_NOTE',
                'The job was disabled automatically after {count} failures in a row.',
                ['count' => $failures]
            );
            $run->ErrorOutput = trim((string) $run->ErrorOutput . "\n\n" . $note);
            $run->write();
        }

        if (!$wasEnabled) {
            // Manual test runs of a disabled job send no mails.
            return;
        }

        try {
            $notifier = FailureNotificationService::create();
            if ($disable) {
                $notifier->notifyAutoDisabled($job, $failures);
            } elseif ($failures === 1) {
                $notifier->notifyFailure($job);
            }
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->warning(sprintf(
                'Scheduler could not send the failure notification for job #%d: %s',
                (int) $job->ID,
                $e->getMessage()
            ));
        }
    }
}
