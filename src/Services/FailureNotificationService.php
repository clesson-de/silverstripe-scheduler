<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Services;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Emails the members configured on SchedulerConfig ("Notify on failure")
 * about failed and automatically disabled jobs.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class FailureNotificationService
{
    use Injectable;

    /**
     * Reports the first failure of a series.
     *
     * @param ScheduledJob $job
     * @return int Number of emails sent.
     */
    public function notifyFailure(ScheduledJob $job): int
    {
        $subject = _t(
            __CLASS__ . '.FAILURE_SUBJECT',
            '[{site}] Scheduler: "{title}" failed',
            ['site' => $this->getSiteName(), 'title' => $job->getTitle()]
        );
        $intro = _t(
            __CLASS__ . '.FAILURE_INTRO',
            'The scheduled task failed. You will not be notified about further failures until it has succeeded again.'
        );
        return $this->send($subject, $this->buildBody($job, $intro));
    }

    /**
     * Reports that a job was disabled after too many failures in a row.
     *
     * @param ScheduledJob $job
     * @param int $failures
     * @return int Number of emails sent.
     */
    public function notifyAutoDisabled(ScheduledJob $job, int $failures): int
    {
        $subject = _t(
            __CLASS__ . '.DISABLED_SUBJECT',
            '[{site}] Scheduler: "{title}" disabled automatically',
            ['site' => $this->getSiteName(), 'title' => $job->getTitle()]
        );
        $intro = _t(
            __CLASS__ . '.DISABLED_INTRO',
            'The scheduled task failed {count} times in a row and was disabled. It will not run again until it is re-enabled in the Scheduler admin.',
            ['count' => $failures]
        );
        return $this->send($subject, $this->buildBody($job, $intro));
    }

    /**
     * @param string $subject
     * @param string $body
     * @return int
     */
    private function send(string $subject, string $body): int
    {
        $recipients = SchedulerConfig::currentRecord()->NotifyMembers();
        $from = (string) Email::config()->get('admin_email');
        $sent = 0;
        foreach ($recipients as $member) {
            if (!$member->Email) {
                continue;
            }
            $email = Email::create();
            if ($from !== '') {
                $email->setFrom($from);
            }
            $email->setTo((string) $member->Email);
            $email->setSubject($subject);
            $email->setBody($body);
            $email->send();
            $sent++;
        }
        return $sent;
    }

    /**
     * @param ScheduledJob $job
     * @param string $intro
     * @return string
     */
    private function buildBody(ScheduledJob $job, string $intro): string
    {
        return '<p>' . $this->escape($intro) . '</p>'
            . '<p><strong>' . $this->escape($job->getTitle()) . '</strong>'
            . ' — ' . $this->escape(JobStatus::label((string) $job->LastStatus)) . '</p>'
            . ($job->LastMessage ? '<pre>' . $this->escape((string) $job->LastMessage) . '</pre>' : '')
            . '<p>' . $this->escape(_t(__CLASS__ . '.OUTRO', 'See Scheduler → History for details.')) . '</p>';
    }

    /**
     * @return string
     */
    private function getSiteName(): string
    {
        return (string) SiteConfig::current_site_config()->Title ?: 'Scheduler';
    }

    /**
     * @param string $value
     * @return string
     */
    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
