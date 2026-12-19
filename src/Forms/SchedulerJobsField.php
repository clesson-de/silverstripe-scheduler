<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Forms;

use Clesson\Silverstripe\Hints\Constants\HintType;
use Clesson\Silverstripe\Hints\Forms\HintField;
use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Services\CronDescriber;
use Clesson\Silverstripe\Scheduler\Services\DetachedRunMonitor;
use Clesson\Silverstripe\Scheduler\Services\JobCancellationService;
use Clesson\Silverstripe\Scheduler\Services\JobRunnerService;
use Clesson\Silverstripe\Scheduler\Services\SchedulerHealthCheck;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldDetailForm;
use SilverStripe\i18n\i18n;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\Security\SecurityToken;
use SilverStripe\View\Requirements;

/**
 * Live job list for the Scheduler admin.
 *
 * Renders a custom, script-driven table instead of a regular GridField: run
 * all / run single job with progress, drag & drop sorting, deletion, a plain
 * language schedule and the last result, refreshed by polling a JSON state
 * endpoint. Sorting, deleting and creating are locked while any job runs —
 * enforced in the browser and on the server.
 *
 * It extends GridField only to reuse GridFieldDetailForm for the existing
 * edit/new routes (`item/<ID>/edit`, `item/new`); none of the GridField
 * markup is rendered.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Forms
 */
class SchedulerJobsField extends GridField
{
    /**
     * @inheritdoc
     */
    private static array $allowed_actions = [
        'state',
        'start',
        'cancel',
        'sort',
        'delete',
        'enable',
    ];

    /**
     * @inheritdoc
     */
    private static array $url_handlers = [
        'state' => 'state',
        'start/$ID' => 'start',
        'cancel/$ID' => 'cancel',
        'sort' => 'sort',
        'delete/$ID' => 'delete',
        'enable/$ID' => 'enable',
    ];

    /**
     * Seconds between two state refreshes while no job is running.
     *
     * @config
     */
    private static int $refresh_seconds = 10;

    /**
     * Milliseconds between two state refreshes while a job is running.
     *
     * @config
     */
    private static int $running_poll_ms = 1500;

    /**
     * Assumed duration in milliseconds for jobs that have never run, used to
     * weight their segment in the "Run all" progress bar.
     *
     * @config
     */
    private static int $fallback_estimate_ms = 10000;

    /**
     * Colours assigned in order to jobs without a configured `scheduler_color`.
     *
     * @config
     */
    private static array $palette = [
        '#0d6efd', '#20c997', '#fd7e14', '#6f42c1', '#d63384',
        '#198754', '#ffc107', '#dc3545', '#0dcaf0', '#6610f2',
    ];

    /** Stylesheet of the HintField used for the setup hints. */
    private const string HINTS_CSS = 'clesson-de/silverstripe-hints:client/admin/dist/bundle.css';

    /** HTTP status returned when an action is refused because jobs are running. */
    private const int STATUS_LOCKED = 409;

    /**
     * @param string $name
     * @param string|null $title
     * @param SS_List|null $dataList
     */
    public function __construct($name, $title = null, ?SS_List $dataList = null)
    {
        parent::__construct($name, $title, $dataList, GridFieldConfig::create()->addComponent(GridFieldDetailForm::create()));
    }

    /**
     * Renders the mount point the browser script builds the table in.
     *
     * @inheritdoc
     */
    public function FieldHolder($properties = []): DBHTMLText
    {
        // Hints can appear later via polling, so their styles are always needed.
        Requirements::css(self::HINTS_CSS);
        return $this->customise(ArrayData::create([
            'ClientConfig' => json_encode($this->getClientConfig(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]))->renderWith(self::class);
    }

    /**
     * Returns the JSON state of all jobs.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function state(HTTPRequest $request): HTTPResponse
    {
        return $this->jsonResponse($this->buildState());
    }

    /**
     * Dispatches one job in a detached subprocess. Must not be called "run":
     * RequestHandler refuses that action name with a 403.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function start(HTTPRequest $request): HTTPResponse
    {
        if ($refusal = $this->refuseInvalidPost($request)) {
            return $refusal;
        }
        $job = $this->findJob((int) $request->param('ID'));
        if (!$job || !$job->canEdit()) {
            return $this->jsonResponse(['error' => 'not_found'], 404);
        }
        if ($job->isRunning()) {
            return $this->jsonResponse(['id' => (int) $job->ID, 'running' => true, 'skipped' => true]);
        }
        $run = JobRunnerService::create()->dispatchJobDetached($job);
        return $this->jsonResponse(['id' => (int) $job->ID, 'running' => true, 'runID' => (int) $run->ID]);
    }

    /**
     * Stops the current run of a job.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function cancel(HTTPRequest $request): HTTPResponse
    {
        if ($refusal = $this->refuseInvalidPost($request)) {
            return $refusal;
        }
        $job = $this->findJob((int) $request->param('ID'));
        if (!$job || !$job->canEdit()) {
            return $this->jsonResponse(['error' => 'not_found'], 404);
        }
        if ($job->RunningSince && DetachedRunMonitor::create()->finaliseCrashedRun($job)) {
            return $this->jsonResponse($this->buildState());
        }
        if ($job->isRunning() && !JobCancellationService::create()->cancel($job)) {
            return $this->jsonResponse(['error' => 'not_stopped'], self::STATUS_LOCKED);
        }
        return $this->jsonResponse($this->buildState());
    }

    /**
     * Stores a new job order. Expects `ids[]` in the desired order.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function sort(HTTPRequest $request): HTTPResponse
    {
        if ($refusal = $this->refuseInvalidPost($request) ?? $this->refuseWhileRunning()) {
            return $refusal;
        }
        $ids = array_values(array_filter(
            array_map('intval', (array) $request->postVar('ids')),
            static fn(int $id): bool => $id > 0
        ));
        $jobs = $this->getJobs()->filter('ID', $ids ?: [0])->map('ID', 'ID')->toArray();

        $sort = 1;
        foreach ($ids as $id) {
            if (!isset($jobs[$id])) {
                continue;
            }
            /** @var ScheduledJob $job */
            $job = ScheduledJob::get()->byID($id);
            if (!$job->canEdit()) {
                return $this->jsonResponse(['error' => 'forbidden'], 403);
            }
            if ((int) $job->Sort !== $sort) {
                $job->Sort = $sort;
                $job->write();
            }
            $sort++;
        }
        return $this->jsonResponse($this->buildState());
    }

    /**
     * Deletes one job.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function delete(HTTPRequest $request): HTTPResponse
    {
        if ($refusal = $this->refuseInvalidPost($request) ?? $this->refuseWhileRunning()) {
            return $refusal;
        }
        $job = $this->findJob((int) $request->param('ID'));
        if (!$job) {
            return $this->jsonResponse(['error' => 'not_found'], 404);
        }
        if (!$job->canDelete()) {
            return $this->jsonResponse(['error' => 'forbidden'], 403);
        }
        $job->delete();
        return $this->jsonResponse($this->buildState());
    }

    /**
     * Re-enables a job, e.g. one the scheduler disabled after repeated
     * failures. Resets its failure counter.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function enable(HTTPRequest $request): HTTPResponse
    {
        if ($refusal = $this->refuseInvalidPost($request)) {
            return $refusal;
        }
        $job = $this->findJob((int) $request->param('ID'));
        if (!$job) {
            return $this->jsonResponse(['error' => 'not_found'], 404);
        }
        if (!$job->canEdit()) {
            return $this->jsonResponse(['error' => 'forbidden'], 403);
        }
        $job->Enabled = true;
        $job->write();
        return $this->jsonResponse($this->buildState());
    }

    /**
     * Returns the jobs shown by this field in display order.
     *
     * @return DataList
     */
    private function getJobs(): DataList
    {
        /** @var DataList $list */
        $list = $this->getList();
        return $list->sort(['Sort' => 'ASC', 'ID' => 'ASC']);
    }

    /**
     * @param int $id
     * @return ScheduledJob|null
     */
    private function findJob(int $id): ?ScheduledJob
    {
        /** @var ScheduledJob|null $job */
        $job = $id > 0 ? $this->getJobs()->byID($id) : null;
        return $job;
    }

    /**
     * Builds the state payload consumed by the browser script.
     *
     * @return array<string, mixed>
     */
    private function buildState(): array
    {
        $describer = CronDescriber::create();
        $palette = (array) static::config()->get('palette');
        $fallbackMs = (int) static::config()->get('fallback_estimate_ms');

        $jobs = [];
        $anyRunning = false;
        $index = 0;
        /** @var ScheduledJob $job */
        foreach ($this->getJobs() as $job) {
            if ($job->RunningSince) {
                DetachedRunMonitor::create()->finaliseCrashedRun($job);
            }
            $running = $job->isRunning();
            $anyRunning = $anyRunning || $running;
            $status = (string) $job->LastStatus;
            $nextRun = $job->Enabled ? $job->getNextRunDate() : null;
            $jobs[] = [
                'id' => (int) $job->ID,
                'title' => (string) $job->getTitle(),
                'description' => (string) $job->Description,
                'enabled' => (bool) $job->Enabled,
                'autoDisabledAt' => $job->isAutoDisabled() ? $this->isoDate((string) $job->AutoDisabledAt) : null,
                'consecutiveFailures' => (int) $job->ConsecutiveFailures,
                'schedule' => $describer->describe((string) $job->CronExpression),
                'cron' => (string) $job->CronExpression,
                'nextRun' => $nextRun?->format(DATE_ATOM),
                'skipOnHolidays' => (bool) $job->SkipOnHolidays,
                'running' => $running,
                'runningSince' => $running ? $this->isoDate((string) $job->RunningSince) : null,
                'lastRunAt' => $this->isoDate((string) $job->LastRunAt),
                'lastStatus' => $status,
                'lastStatusLabel' => $status !== '' ? JobStatus::label($status) : '',
                'lastMessage' => (string) $job->LastMessage,
                'lastDurationMs' => (int) $job->LastDurationMs,
                'estimatedMs' => (int) $job->LastDurationMs > 0 ? (int) $job->LastDurationMs : $fallbackMs,
                'color' => $job->getTaskColor() ?? ($palette ? $palette[$index % count($palette)] : null),
                'icon' => $job->getTaskIcon(),
                'editUrl' => $this->Link('item/' . (int) $job->ID . '/edit'),
                'canEdit' => $job->canEdit(),
                'canDelete' => $job->canDelete(),
            ];
            $index++;
        }

        return [
            'running' => $anyRunning,
            'jobs' => $jobs,
            'healthHtml' => $this->renderHealthHints(),
            'runnerLastSeen' => $this->isoDate((string) SchedulerConfig::currentRecord()->RunnerLastSeenAt),
        ];
    }

    /**
     * Renders one HintField per setup issue found by SchedulerHealthCheck.
     * Returned as HTML so the browser script can refresh the hints together
     * with the job state.
     *
     * @return string
     */
    private function renderHealthHints(): string
    {
        $html = '';
        foreach (SchedulerHealthCheck::create()->getIssues() as $index => $issue) {
            $content = '<p>' . htmlspecialchars($issue['message'], ENT_QUOTES, 'UTF-8') . '</p>';
            if ($issue['command']) {
                $content .= '<pre><code>' . htmlspecialchars($issue['command'], ENT_QUOTES, 'UTF-8') . '</code></pre>';
            }
            $hint = HintField::create('SchedulerHealth_' . $index . '_' . $issue['code'], $issue['title'], $content)
                ->setType($issue['level'] === SchedulerHealthCheck::LEVEL_ERROR ? HintType::DANGER : HintType::WARNING);
            $html .= (string) $hint->FieldHolder();
        }
        return $html;
    }

    /**
     * Returns the static configuration handed to the browser script.
     *
     * @return array<string, mixed>
     */
    private function getClientConfig(): array
    {
        return [
            'urls' => [
                'state' => $this->Link('state'),
                'start' => $this->Link('start'),
                'cancel' => $this->Link('cancel'),
                'sort' => $this->Link('sort'),
                'delete' => $this->Link('delete'),
                'enable' => $this->Link('enable'),
                'create' => singleton(ScheduledJob::class)->canCreate() ? $this->Link('item/new') : null,
            ],
            'token' => ['name' => SecurityToken::inst()->getName(), 'value' => SecurityToken::inst()->getValue()],
            'refreshMs' => max(1, (int) static::config()->get('refresh_seconds')) * 1000,
            'runningPollMs' => max(250, (int) static::config()->get('running_poll_ms')),
            'locale' => str_replace('_', '-', i18n::get_locale()),
            'successStatus' => JobStatus::SUCCESS,
            'cancelledStatus' => JobStatus::CANCELLED,
            'state' => $this->buildState(),
            'i18n' => $this->getClientTranslations(),
        ];
    }

    /**
     * Returns the translated UI strings for the browser script.
     *
     * @return array<string, string>
     */
    private function getClientTranslations(): array
    {
        return [
            'runAll' => _t(__CLASS__ . '.RUN_ALL', 'Run all tasks in sequence'),
            'runNow' => _t(__CLASS__ . '.RUN_NOW', 'Run job now'),
            'cancel' => _t(__CLASS__ . '.CANCEL', 'Stop job'),
            'confirmCancel' => _t(__CLASS__ . '.CONFIRM_CANCEL', 'Stop job "{title}"? Steps already completed are not undone.'),
            'cancelFailed' => _t(__CLASS__ . '.CANCEL_FAILED', '"{title}" could not be stopped: no process was found on the server, or it did not respond.'),
            'startFailed' => _t(__CLASS__ . '.START_FAILED', '"{title}" could not be started (error {status}).'),
            'edit' => _t(__CLASS__ . '.EDIT', 'Edit'),
            'delete' => _t(__CLASS__ . '.DELETE', 'Delete'),
            'confirmDelete' => _t(__CLASS__ . '.CONFIRM_DELETE', 'Delete job "{title}"?'),
            'newJob' => _t(__CLASS__ . '.NEW_JOB', 'Add job'),
            'drag' => _t(__CLASS__ . '.DRAG', 'Drag to reorder'),
            'colTask' => _t(__CLASS__ . '.COL_TASK', 'Task'),
            'colSchedule' => _t(__CLASS__ . '.COL_SCHEDULE', 'Schedule'),
            'colLastRun' => _t(__CLASS__ . '.COL_LAST_RUN', 'Last run'),
            'colStatus' => _t(__CLASS__ . '.COL_STATUS', 'Status'),
            'nextRun' => _t(__CLASS__ . '.NEXT_RUN', 'next: {date}'),
            'never' => _t(__CLASS__ . '.NEVER', 'never'),
            'running' => _t(__CLASS__ . '.RUNNING', 'running'),
            'runningSince' => _t(__CLASS__ . '.RUNNING_SINCE', 'running since {date}'),
            'disabled' => _t(__CLASS__ . '.DISABLED', 'disabled'),
            'autoDisabled' => _t(__CLASS__ . '.AUTO_DISABLED', 'disabled automatically'),
            'autoDisabledInfo' => _t(__CLASS__ . '.AUTO_DISABLED_INFO', 'Disabled after {count} failures in a row on {date}.'),
            'enable' => _t(__CLASS__ . '.ENABLE', 'Re-enable'),
            'skipHolidays' => _t(__CLASS__ . '.SKIP_HOLIDAYS', 'not on public holidays'),
            'locked' => _t(__CLASS__ . '.LOCKED', 'Sorting, adding and deleting are disabled while jobs are running.'),
            'noJobs' => _t(__CLASS__ . '.NO_JOBS', 'No jobs yet.'),
            'noEnabled' => _t(__CLASS__ . '.NO_ENABLED', 'No enabled jobs.'),
            'step' => _t(__CLASS__ . '.STEP', '({index}/{total}) {title} …'),
            'stepFailed' => _t(__CLASS__ . '.STEP_FAILED', 'Error in "{title}": {message}'),
            'done' => _t(__CLASS__ . '.DONE', 'Done.'),
            'requestFailed' => _t(__CLASS__ . '.REQUEST_FAILED', 'The request failed. Please reload the page.'),
            'timeout' => _t(__CLASS__ . '.TIMEOUT', 'timeout'),
            'runnerLastSeen' => _t(__CLASS__ . '.RUNNER_LAST_SEEN', 'Scheduler runner last called: {date}'),
        ];
    }

    /**
     * Refuses anything but a POST carrying a valid security token.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse|null
     */
    private function refuseInvalidPost(HTTPRequest $request): ?HTTPResponse
    {
        if (!$request->isPOST()) {
            return $this->jsonResponse(['error' => 'method_not_allowed'], 405);
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->jsonResponse(['error' => 'invalid_token'], 400);
        }
        return null;
    }

    /**
     * Refuses structural changes while any job of this list is running.
     *
     * @return HTTPResponse|null
     */
    private function refuseWhileRunning(): ?HTTPResponse
    {
        foreach ($this->getJobs()->exclude('RunningSince', null) as $job) {
            /** @var ScheduledJob $job */
            if ($job->isRunning()) {
                return $this->jsonResponse(['error' => 'locked'], self::STATUS_LOCKED);
            }
        }
        return null;
    }

    /**
     * Converts a stored datetime to ISO 8601 with offset, or null.
     *
     * @param string $value
     * @return string|null
     */
    private function isoDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->format(DATE_ATOM);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param int $status
     * @return HTTPResponse
     */
    private function jsonResponse(array $data, int $status = 200): HTTPResponse
    {
        $response = HTTPResponse::create(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $status);
        $response->addHeader('Content-Type', 'application/json');
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }
}
