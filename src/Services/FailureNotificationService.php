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
 * Emails the members configured on SchedulerConfig about jobs that failed
 * during a manual "Run all" sequence in the CMS.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Services
 */
class FailureNotificationService
{
    use Injectable;

    /**
     * Sends one email per recipient listing the given failed jobs.
     *
     * @param int[] $jobIds
     * @return int Number of emails sent.
     */
    public function notify(array $jobIds): int
    {
        $jobIds = array_values(array_filter(array_map('intval', $jobIds), static fn(int $id): bool => $id > 0));
        if (!$jobIds) {
            return 0;
        }

        $recipients = SchedulerConfig::currentRecord()->NotifyMembers();
        if (!$recipients->count()) {
            return 0;
        }

        /** @var ScheduledJob[] $failedJobs */
        $failedJobs = ScheduledJob::get()->filter('ID', $jobIds)->toArray();
        if (!$failedJobs) {
            return 0;
        }

        $siteName = (string) SiteConfig::current_site_config()->Title;
        $subject = _t(
            __CLASS__ . '.SUBJECT',
            '[{site}] Scheduler: {count} task(s) failed',
            ['site' => $siteName ?: 'Scheduler', 'count' => count($failedJobs)]
        );
        $body = $this->buildBody($failedJobs);

        $sent = 0;
        $from = (string) Email::config()->get('admin_email');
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
     * @param ScheduledJob[] $failedJobs
     * @return string
     */
    private function buildBody(array $failedJobs): string
    {
        $rows = '';
        foreach ($failedJobs as $job) {
            $rows .= '<li><strong>' . $this->escape((string) $job->getTitle()) . '</strong>'
                . ' — ' . $this->escape(JobStatus::label((string) $job->LastStatus))
                . ($job->LastMessage ? ': ' . $this->escape((string) $job->LastMessage) : '')
                . '</li>';
        }
        return '<p>' . $this->escape(_t(
            __CLASS__ . '.INTRO',
            'The following tasks failed during the manual run in the Scheduler admin:'
        )) . '</p>'
            . '<ul>' . $rows . '</ul>'
            . '<p>' . $this->escape(_t(__CLASS__ . '.OUTRO', 'See Scheduler → History for details.')) . '</p>';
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
