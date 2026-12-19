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

    /** Template of the email. Websites can replace it with a template of the same name. */
    private const string TEMPLATE = 'Clesson\\Silverstripe\\Scheduler\\Email\\FailureNotification';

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
        return $this->send($subject, $this->getTemplateData($job, $intro));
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
        return $this->send($subject, $this->getTemplateData($job, $intro));
    }

    /**
     * @param string $subject
     * @param array<string, string> $data
     * @return int
     */
    private function send(string $subject, array $data): int
    {
        $recipients = SchedulerConfig::currentRecord()->NotifyMembers();
        $sent = 0;
        foreach ($recipients as $member) {
            if (!$member->Email) {
                continue;
            }
            // Email sets the sender from admin_email itself, which may be a string or an array.
            $email = Email::create();
            $email->setTo((string) $member->Email);
            $email->setSubject($subject);
            $email->setHTMLTemplate(self::TEMPLATE);
            $email->setData(['Subject' => $subject] + $data);
            $email->send();
            $sent++;
        }
        return $sent;
    }

    /**
     * Returns the values of the template, which escapes them itself.
     *
     * @param ScheduledJob $job
     * @param string $intro
     * @return array<string, string>
     */
    private function getTemplateData(ScheduledJob $job, string $intro): array
    {
        return [
            'JobTitle' => $job->getTitle(),
            'StatusLabel' => JobStatus::label((string) $job->LastStatus),
            'Intro' => $intro,
            'Message' => (string) $job->LastMessage,
            'Outro' => _t(__CLASS__ . '.OUTRO', 'See Scheduler → History for details.'),
        ];
    }

    /**
     * @return string
     */
    private function getSiteName(): string
    {
        return (string) SiteConfig::current_site_config()->Title ?: 'Scheduler';
    }
}
