<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Models;

use Clesson\Silverstripe\Scheduler\Forms\SchedulerJobsField;
use Clesson\Silverstripe\Scheduler\Forms\GridFieldConfig_RunsInSchedulerAdmin;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\ListboxField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\HasManyList;
use SilverStripe\ORM\ManyManyList;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * Central configuration record for the Scheduler module.
 *
 * Managed as a single record via SingleRecordAdmin.
 *
 * @property string|null $RunnerLastSeenAt Last time SchedulerRunTask was invoked by the server cron.
 * @method HasManyList|ScheduledJob[] Jobs()
 * @method HasManyList|ScheduledJobRun[] Runs()
 * @method ManyManyList|Member[] NotifyMembers()
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Models
 */
class SchedulerConfig extends DataObject
{
    /**
     * @inheritdoc
     */
    private static string $table_name = 'Scheduler_Config';

    /**
     * @inheritdoc
     */
    private static string $default_sort = 'Created DESC';

    /**
     * @inheritdoc
     */
    private static string $general_search_field = 'ID';

    /**
     * @inheritdoc
     */
    private static array $db = [
        'RunnerLastSeenAt' => 'Datetime',
    ];

    /**
     * @inheritdoc
     */
    private static array $has_many = [
        'Jobs' => ScheduledJob::class . '.Config',
        'Runs' => ScheduledJobRun::class . '.Config',
    ];

    /**
     * @inheritdoc
     */
    private static array $many_many = [
        'NotifyMembers' => Member::class,
    ];

    /**
     * Returns the single configuration record, creating one if none exists.
     *
     * @return static
     */
    public static function currentRecord(): static
    {
        $record = static::get()->setUseCache(true)->first();
        if (!$record) {
            $record = static::create();
            $record->write();
        }
        return $record;
    }

    /**
     * Ensures at least one SchedulerConfig record exists in the database.
     *
     * @inheritdoc
     */
    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();

        if (static::get()->count() === 0) {
            $record = static::create();
            $record->write();
            DB::alteration_message('Created default SchedulerConfig record', 'created');
        }
    }

    /**
     * @inheritdoc
     */
    public function fieldLabels($includerelations = true): array
    {
        $labels = parent::fieldLabels($includerelations);
        $labels['Jobs'] = _t(__CLASS__ . '.JOBS', 'Jobs');
        $labels['Runs'] = _t(__CLASS__ . '.RUNS', 'History');
        $labels['Settings'] = _t(__CLASS__ . '.SETTINGS', 'Settings');
        $labels['NotifyMembers'] = _t(__CLASS__ . '.NOTIFY_MEMBERS', 'Notify on failure');
        return $labels;
    }

    /**
     * @inheritdoc
     */
    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        $fields->removeByName(['Jobs', 'Runs', 'RunnerLastSeenAt']);

        $jobsField = SchedulerJobsField::create('Jobs', '', $this->Jobs());

        /** @var GridField $runsField */
        $runsField = GridField::create(
            'Runs',
            '',
            // The ID keeps runs of the same second in a fixed order across pages.
            ScheduledJobRun::get()->sort(['Created' => 'DESC', 'ID' => 'DESC'])->limit(200),
            GridFieldConfig_RunsInSchedulerAdmin::create()
        );

        $notifyField = ListboxField::create(
            'NotifyMembers',
            $this->fieldLabel('NotifyMembers'),
            Member::get()->map('ID', 'Name')->toArray()
        );
        $notifyField->setDescription(_t(
            __CLASS__ . '.NOTIFY_MEMBERS_DESC',
            'Members to email on the first failure of a task in a series and when a task is disabled automatically.'
        ));
        $fields->addFieldToTab('Root.Main', $jobsField);
        $fields->fieldByName('Root.Main')->setTitle($this->fieldLabel('Jobs'));

        $fields->addFieldToTab('Root.' . $this->fieldLabel('Runs'), $runsField);
        $fields->addFieldToTab('Root.' . $this->fieldLabel('Settings'), $notifyField);

        return $fields;
    }

    /**
     * Records that the runner task has just been invoked. Used by the health
     * check to detect a missing or broken server cron.
     *
     * @return void
     */
    public function markRunnerSeen(): void
    {
        $this->RunnerLastSeenAt = DBDatetime::now()->getValue();
        $this->write();
    }

    /**
     * Returns a human-readable title.
     *
     * @return string
     */
    public function getTitle(): string
    {
        return _t(__CLASS__ . '.TITLE', 'Scheduler');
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
    public function canEdit($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    /**
     * The single SchedulerConfig record must not be deleted.
     *
     * @inheritdoc
     */
    public function canDelete($member = null): bool
    {
        return false;
    }

    /**
     * @inheritdoc
     */
    public function canView($member = null): bool
    {
        return Permission::check('ADMIN', 'any', $member);
    }
}
