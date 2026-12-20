<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Forms\GridField\GridFieldFilter_RunStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJob;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use Clesson\Silverstripe\Scheduler\Tasks\SchedulerRunTask;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldLazyLoader;
use SilverStripe\ORM\DataObject;

/**
 * Verifies that both history lists load their rows only when their tab is opened.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class RunsLazyLoadingTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** Creates a job with one successful and one failed run. */
    private function createJob(): ScheduledJob
    {
        $this->logInWithPermission('ADMIN');
        $job = ScheduledJob::create([
            'TaskClass' => SchedulerRunTask::class,
            'ConfigID' => SchedulerConfig::currentRecord()->ID,
        ]);
        $job->write();
        foreach ([JobStatus::SUCCESS, JobStatus::FAILURE] as $status) {
            ScheduledJobRun::create(['JobID' => $job->ID, 'Status' => $status])->write();
        }
        return $job;
    }

    /** Returns the history grid inside the record's real CMS form. */
    private function historyGrid(DataObject $record, bool $tabOpened): GridField
    {
        $fields = $record->getCMSFields();
        $form = Form::create(Controller::curr(), 'RunsLazyLoadingTest', $fields, FieldList::create());
        $form->setFormAction('/test');
        /** @var GridField $grid */
        $grid = $fields->dataFieldByName('Runs');
        if ($tabOpened) {
            // Sent by the CMS when it reloads a single GridField.
            $request = new HTTPRequest('POST', '/');
            $request->setSession(new Session([]));
            $request->addHeader('X-Pjax', 'CurrentField');
            $grid->setRequest($request);
        }
        return $grid;
    }

    /** The form itself contains no rows; opening the tab delivers them. */
    public function testRowsAreLoadedWhenTheTabIsOpened(): void
    {
        $job = $this->createJob();
        foreach ([SchedulerConfig::currentRecord(), $job] as $record) {
            $initial = $this->historyGrid($record, false);
            $html = (string) $initial->FieldHolder();
            self::assertStringContainsString('grid-field--lazy-loadable', $html, $record::class);
            self::assertCount(0, $initial->getManipulatedList(), $record::class);

            $opened = $this->historyGrid($record, true);
            $html = (string) $opened->FieldHolder();
            self::assertStringContainsString('grid-field--lazy-loaded', $html, $record::class);
            self::assertCount(2, $opened->getManipulatedList(), $record::class);
        }
    }

    /** An applied status filter restricts the rows that are loaded later. */
    public function testStatusFilterAppliesToLazyLoadedRows(): void
    {
        $this->createJob();
        $grid = $this->historyGrid(SchedulerConfig::currentRecord(), true);
        $grid->State->{GridFieldFilter_RunStatus::STATE} = JobStatus::FAILURE;
        self::assertSame([JobStatus::FAILURE], $grid->getManipulatedList()->column('Status'));
    }

    /** The script-driven job list renders its own rows and must never start empty. */
    public function testJobListIsNotLazyLoaded(): void
    {
        $this->createJob();
        $jobs = SchedulerConfig::currentRecord()->getCMSFields()->dataFieldByName('Jobs');
        self::assertNull($jobs->getConfig()->getComponentByType(GridFieldLazyLoader::class));
    }
}
