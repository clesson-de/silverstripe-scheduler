<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Models;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Forms\CronScheduleField;
use Clesson\Silverstripe\Scheduler\Forms\GridFieldConfig_RunsInScheduledJob;
use Clesson\Silverstripe\Scheduler\Services\GermanHolidays;
use Clesson\Silverstripe\Scheduler\Services\JobRunnerService;
use Cron\CronExpression;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\BuildTask;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\HasManyList;
use SilverStripe\Security\Permission;

/**
 * A single scheduled job. Represents one BuildTask that is executed on a
 * cron-like schedule by SchedulerRunTask.
 *
 * @property string $Description
 * @property string $TaskClass
 * @property string $CronExpression
 * @property bool $Enabled
 * @property bool $SkipOnHolidays
 * @property int $MaxRuntimeSeconds
 * @property int $Sort
 * @property DBDatetime $LastRunAt
 * @property string $LastStatus
 * @property string $LastMessage
 * @property int $LastDurationMs
 * @property DBDatetime $RunningSince
 * @property int $ConsecutiveFailures
 * @property DBDatetime $AutoDisabledAt
 * @property int $ConfigID
 * @method SchedulerConfig Config()
 * @method HasManyList|ScheduledJobRun[] Runs()
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Models
 */
class ScheduledJob extends DataObject
{
    /** Prefix identifying a Silverstripe admin font icon in `scheduler_icon`. */
    private const string FONT_ICON_PREFIX = 'font-icon-';

    /** Upper bound of consecutive holiday dates skipped when computing the next run. */
    private const int MAX_HOLIDAY_SKIPS = 30;

    /** Seconds added to the maximum runtime before a RunningSince lock counts as stale. */
    private const int STALE_GRACE_SECONDS = 60;

    /**
     * @inheritdoc
     */
    private static string $table_name = 'Scheduler_Job';

    /**
     * @inheritdoc
     */
    private static string $default_sort = 'Sort ASC, ID ASC';

    /**
     * @inheritdoc
     */
    private static array $db = [
        'Description' => 'Text',
        'TaskClass' => 'Varchar(255)',
        'CronExpression' => 'Varchar(100)',
        'Enabled' => 'Boolean',
        'SkipOnHolidays' => 'Boolean',
        'MaxRuntimeSeconds' => 'Int',
        'Sort' => 'Int',
        'LastRunAt' => 'Datetime',
        'LastStatus' => 'Varchar(20)',
        'LastMessage' => 'Text',
        'LastDurationMs' => 'Int',
        'RunningSince' => 'Datetime',
        'ConsecutiveFailures' => 'Int',
        'AutoDisabledAt' => 'Datetime',
    ];

    /**
     * Number of failed runs in a row after which a job is disabled
     * automatically. 0 disables the limit (not recommended).
     *
     * @config
     */
    private static int $max_consecutive_failures = 5;

    /**
     * @inheritdoc
     */
    private static array $has_one = [
        'Config' => SchedulerConfig::class,
    ];

    /**
     * @inheritdoc
     */
    private static array $has_many = [
        'Runs' => ScheduledJobRun::class . '.Job',
    ];

    /**
     * @inheritdoc
     */
    private static array $defaults = [
        'Enabled' => true,
        'CronExpression' => '*/15 * * * *',
        'MaxRuntimeSeconds' => 300,
    ];

    /**
     * @inheritdoc
     */
    private static array $summary_fields = [
        'TaskClass',
        'CronExpression',
        'Enabled.Nice',
        'LastRunAt.Nice',
        'LastStatus',
    ];

    /**
     * @inheritdoc
     */
    public function fieldLabels($includerelations = true): array
    {
        $labels = parent::fieldLabels($includerelations);
        $labels['Description']      = _t(__CLASS__ . '.DESCRIPTION', 'Description');
        $labels['TaskClass']        = _t(__CLASS__ . '.TASK_CLASS', 'Task');
        $labels['CronExpression']   = _t(__CLASS__ . '.CRON_EXPRESSION', 'Cron expression');
        $labels['Enabled']          = _t(__CLASS__ . '.ENABLED', 'Enabled');
        $labels['SkipOnHolidays']   = _t(__CLASS__ . '.SKIP_ON_HOLIDAYS', 'Skip on public holidays');
        $labels['MaxRuntimeSeconds'] = _t(__CLASS__ . '.MAX_RUNTIME_SECONDS', 'Max runtime (seconds)');
        $labels['LastRunAt']        = _t(__CLASS__ . '.LAST_RUN_AT', 'Last run');
        $labels['LastStatus']       = _t(__CLASS__ . '.LAST_STATUS', 'Last status');
        $labels['LastMessage']      = _t(__CLASS__ . '.LAST_MESSAGE', 'Last message');
        $labels['LastDurationMs']   = _t(__CLASS__ . '.LAST_DURATION_MS', 'Last duration (ms)');
        $labels['RunningSince']     = _t(__CLASS__ . '.RUNNING_SINCE', 'Running since');
        $labels['ConsecutiveFailures'] = _t(__CLASS__ . '.CONSECUTIVE_FAILURES', 'Failures in a row');
        $labels['AutoDisabledAt']   = _t(__CLASS__ . '.AUTO_DISABLED_AT', 'Disabled automatically at');
        $labels['Runs']             = _t(__CLASS__ . '.RUNS', 'History');
        return $labels;
    }

    /**
     * @inheritdoc
     */
    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        $fields->removeByName([
            'Description', 'TaskClass', 'CronExpression', 'Enabled', 'SkipOnHolidays',
            'MaxRuntimeSeconds', 'Sort',
            'LastRunAt', 'LastStatus', 'LastMessage', 'LastDurationMs',
            'RunningSince', 'ConfigID', 'Runs', 'ConsecutiveFailures', 'AutoDisabledAt',
        ]);

        $fields->addFieldsToTab('Root.Main', [
            DropdownField::create(
                'TaskClass',
                $this->fieldLabel('TaskClass'),
                $this->getTaskClassOptions()
            )->setEmptyString('— ' . _t(__CLASS__ . '.SELECT_TASK', 'Select task') . ' —'),
            CronScheduleField::create('CronExpression', $this->fieldLabel('CronExpression')),
            NumericField::create('MaxRuntimeSeconds', $this->fieldLabel('MaxRuntimeSeconds'))
                ->setDescription(_t(
                    __CLASS__ . '.MAX_RUNTIME_DESC',
                    'Subprocess is killed after this many seconds. 0 = unlimited.'
                )),
            CheckboxField::create('Enabled', $this->fieldLabel('Enabled')),
            CheckboxField::create('SkipOnHolidays', $this->fieldLabel('SkipOnHolidays'))
                ->setDescription(_t(
                    __CLASS__ . '.SKIP_ON_HOLIDAYS_DESC',
                    'When enabled, this job is skipped on nationwide German public holidays.'
                )),
            TextareaField::create('Description', $this->fieldLabel('Description'))
                ->setRows(3)
                ->setDescription(_t(
                    __CLASS__ . '.DESCRIPTION_DESC',
                    'Optional note about this job.'
                )),
        ]);

        if ($this->isAutoDisabled()) {
            $fields->addFieldToTab('Root.Main', ReadonlyField::create('AutoDisabledAt', $this->fieldLabel('AutoDisabledAt'))
                ->setDescription(_t(
                    __CLASS__ . '.AUTO_DISABLED_DESC',
                    'This job was disabled after too many failures in a row. Enabling it resets the counter.'
                )), 'Enabled');
        }

        if ($this->isInDB()) {
            $fields->addFieldsToTab('Root.' . _t(__CLASS__ . '.EXECUTION_TAB', 'Execution'), [
                ReadonlyField::create('LastRunAt', $this->fieldLabel('LastRunAt')),
                ReadonlyField::create('LastStatus', $this->fieldLabel('LastStatus'))
                    ->setValue(JobStatus::label((string) $this->LastStatus)),
                ReadonlyField::create('LastDurationMs', $this->fieldLabel('LastDurationMs')),
                ReadonlyField::create('LastMessage', $this->fieldLabel('LastMessage')),
                ReadonlyField::create('RunningSince', $this->fieldLabel('RunningSince')),
                ReadonlyField::create('ConsecutiveFailures', $this->fieldLabel('ConsecutiveFailures')),
                LiteralField::create(
                    'NextRunInfo',
                    '<p><strong>' . _t(__CLASS__ . '.NEXT_RUN', 'Next scheduled run') . ':</strong> '
                    . htmlspecialchars($this->getNextRunDescription()) . '</p>'
                ),
            ]);

            /** @var GridField $runsField */
            $runsField = GridField::create(
                'Runs',
                '',
                $this->Runs()->sort('Created DESC')->limit(100),
                GridFieldConfig_RunsInScheduledJob::create()
            );
            $fields->addFieldToTab('Root.' . $this->fieldLabel('Runs'), $runsField);
        }

        return $fields;
    }

    /**
     * Re-enabling a job (by hand) resets the failure counter and the marker
     * of an automatic deactivation.
     *
     * @inheritdoc
     */
    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();
        if ($this->Enabled && $this->isChanged('Enabled', DataObject::CHANGE_VALUE)) {
            $this->ConsecutiveFailures = 0;
            $this->AutoDisabledAt = null;
        }
    }

    /**
     * Whether the job was disabled by the scheduler after repeated failures.
     *
     * @return bool
     */
    public function isAutoDisabled(): bool
    {
        return !$this->Enabled && (bool) $this->AutoDisabledAt;
    }

    /**
     * Returns the configured failure limit; 0 means no limit.
     *
     * @return int
     */
    public static function getMaxConsecutiveFailures(): int
    {
        return max(0, (int) static::config()->get('max_consecutive_failures'));
    }

    /**
     * Returns the display title used in the CMS. Derived from the selected
     * task class (its BuildTask title) since jobs don't have a title field.
     *
     * @return string
     */
    public function getTitle(): string
    {
        if ($this->TaskClass && class_exists($this->TaskClass)) {
            try {
                /** @var BuildTask $instance */
                $instance = \SilverStripe\Core\Injector\Injector::inst()->create($this->TaskClass);
                $label = $instance->getTitle();
                if ($label !== '') {
                    return $label;
                }
            } catch (\Throwable) {
                // fall through
            }
            return substr(strrchr($this->TaskClass, '\\') ?: $this->TaskClass, 1) ?: $this->TaskClass;
        }
        return _t(__CLASS__ . '.NEW_JOB', 'New scheduled job');
    }

    /**
     * Returns a list of executable task classes suitable for the TaskClass dropdown.
     *
     * @return array<string, string>
     */
    public function getTaskClassOptions(): array
    {
        $result = [];
        foreach (ClassInfo::subclassesFor(BuildTask::class, false) as $class) {
            // Skip this module's own runner/executor to avoid recursion.
            if ($class === \Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask::class) {
                continue;
            }
            if ($class === \Clesson\Silverstripe\Scheduler\Tasks\ScheduledJobExecuteTask::class) {
                continue;
            }
            try {
                /** @var BuildTask $instance */
                $instance = \SilverStripe\Core\Injector\Injector::inst()->create($class);
                $title = $instance->getTitle();
            } catch (\Throwable) {
                $title = $class;
            }
            $result[$class] = $title !== '' ? $title : $class;
        }
        asort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    /**
     * Returns whether this job is due to run at the given moment based on
     * its cron expression and LastRunAt.
     *
     * @param \DateTimeInterface|null $now
     * @return bool
     */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        if (!$this->Enabled) {
            return false;
        }
        if (!$this->CronExpression) {
            return false;
        }
        if (!CronExpression::isValidExpression($this->CronExpression)) {
            return false;
        }

        $now = $now ?? new \DateTimeImmutable();
        if ($this->SkipOnHolidays && GermanHolidays::isHoliday($now)) {
            return false;
        }
        $cron = new CronExpression($this->CronExpression);

        // Consider a job "due" if the previous scheduled run is on or after LastRunAt.
        $previous = $cron->getPreviousRunDate($now, 0, true);
        if ($previous > $now) {
            return false;
        }

        $lastRun = $this->LastRunAt ? new \DateTimeImmutable((string) $this->LastRunAt) : null;
        if ($lastRun && $lastRun >= $previous) {
            return false;
        }

        return true;
    }

    /**
     * Returns the next scheduled run time as a human-readable string, or a
     * hint if the expression is invalid.
     *
     * @return string
     */
    public function getNextRunDescription(): string
    {
        $next = $this->getNextRunDate();
        return $next
            ? $next->format('Y-m-d H:i:s')
            : _t(__CLASS__ . '.INVALID_EXPRESSION', 'invalid cron expression');
    }

    /**
     * Returns the next moment the job is scheduled to run, skipping German
     * public holidays when SkipOnHolidays is set. Null for an invalid
     * expression or when no run date can be determined.
     *
     * @param \DateTimeInterface|null $now
     * @return \DateTimeImmutable|null
     */
    public function getNextRunDate(?\DateTimeInterface $now = null): ?\DateTimeImmutable
    {
        if (!$this->CronExpression || !CronExpression::isValidExpression($this->CronExpression)) {
            return null;
        }
        try {
            $cron = new CronExpression($this->CronExpression);
            $now = $now ?? new \DateTimeImmutable();
            for ($nth = 0; $nth < self::MAX_HOLIDAY_SKIPS; $nth++) {
                $next = \DateTimeImmutable::createFromInterface($cron->getNextRunDate($now, $nth));
                if (!$this->SkipOnHolidays || !GermanHolidays::isHoliday($next)) {
                    return $next;
                }
            }
        } catch (\Throwable) {
            // invalid or unsatisfiable expression
        }
        return null;
    }

    /**
     * Returns whether the job is currently executing. A RunningSince lock
     * older than the job's maximum runtime (or the runner's subprocess
     * timeout when unlimited) plus a grace period counts as stale, so a
     * crashed subprocess cannot block the CMS forever.
     *
     * @param \DateTimeInterface|null $now
     * @return bool
     */
    public function isRunning(?\DateTimeInterface $now = null): bool
    {
        if (!$this->RunningSince) {
            return false;
        }
        $maxSeconds = (int) $this->MaxRuntimeSeconds > 0
            ? (int) $this->MaxRuntimeSeconds
            : (int) JobRunnerService::config()->get('default_subprocess_timeout');
        $since = new \DateTimeImmutable((string) $this->RunningSince);
        $now = $now ?? new \DateTimeImmutable();
        return $now->getTimestamp() - $since->getTimestamp() <= $maxSeconds + self::STALE_GRACE_SECONDS;
    }

    /**
     * Returns the optional icon configured on the task class via
     * `scheduler_icon`: either a Silverstripe font-icon class
     * (`font-icon-*`) or a module resource / URL to an image. Null when
     * nothing is configured, so the UI falls back to its default icon.
     *
     * @return array{type: string, value: string}|null
     */
    public function getTaskIcon(): ?array
    {
        $icon = trim((string) $this->getTaskDisplayConfig('scheduler_icon'));
        if ($icon === '') {
            return null;
        }
        if (str_starts_with($icon, self::FONT_ICON_PREFIX)) {
            return ['type' => 'class', 'value' => $icon];
        }
        try {
            $url = ModuleResourceLoader::resourceURL($icon);
        } catch (\Throwable) {
            return null;
        }
        return $url ? ['type' => 'url', 'value' => (string) $url] : null;
    }

    /**
     * Returns the optional colour configured on the task class via
     * `scheduler_color` (hex notation), or null.
     *
     * @return string|null
     */
    public function getTaskColor(): ?string
    {
        $color = trim((string) $this->getTaskDisplayConfig('scheduler_color'));
        return preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $color) ? $color : null;
    }

    /**
     * Reads a display option from the config of the job's task class.
     *
     * @param string $name
     * @return mixed
     */
    private function getTaskDisplayConfig(string $name): mixed
    {
        if (!$this->TaskClass || !class_exists($this->TaskClass)) {
            return null;
        }
        return Config::inst()->get($this->TaskClass, $name);
    }

    /**
     * Validates the cron expression and task class before write.
     *
     * @inheritdoc
     */
    public function validate(): ValidationResult
    {
        $result = parent::validate();

        if ($this->CronExpression && !CronExpression::isValidExpression($this->CronExpression)) {
            $result->addError(_t(
                __CLASS__ . '.ERROR_INVALID_CRON',
                'The cron expression is not valid.'
            ));
        }

        if ($this->TaskClass && !is_subclass_of($this->TaskClass, BuildTask::class)) {
            $result->addError(_t(
                __CLASS__ . '.ERROR_INVALID_TASK_CLASS',
                'The selected task class is not a valid BuildTask.'
            ));
        }

        return $result;
    }

    /**
     * @inheritdoc
     */
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /**
     * @inheritdoc
     */
    public function canEdit($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /**
     * @inheritdoc
     */
    public function canCreate($member = null, $context = []): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /**
     * @inheritdoc
     */
    public function canDelete($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }
}
