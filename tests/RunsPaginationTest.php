<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Constants\JobStatus;
use Clesson\Silverstripe\Scheduler\Forms\GridField\GridFieldFilter_RunStatus;
use Clesson\Silverstripe\Scheduler\Models\ScheduledJobRun;
use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Verifies the paging of the global history in the scheduler.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class RunsPaginationTest extends SapphireTest
{
    /** More runs than the history shows in total (200). */
    private const int RUNS = 205;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');
        // The same second for all runs: only the ID can keep their order stable.
        DBDatetime::set_mock_now('2026-01-01 12:00:00');
        for ($i = 1; $i <= self::RUNS; $i++) {
            $status = $i % 5 === 0 ? JobStatus::FAILURE : JobStatus::SUCCESS;
            ScheduledJobRun::create(['Status' => $status])->write();
        }
    }

    /** Returns the history grid of the scheduler as reloaded by the CMS. */
    private function historyGrid(): GridField
    {
        $fields = SchedulerConfig::currentRecord()->getCMSFields();
        $form = Form::create(Controller::curr(), 'RunsPaginationTest', $fields, FieldList::create());
        $form->setFormAction('/test');
        $request = new HTTPRequest('POST', '/');
        $request->setSession(new Session([]));
        $request->addHeader('X-Pjax', 'CurrentField');
        /** @var GridField $grid */
        $grid = $fields->dataFieldByName('Runs');
        $grid->setRequest($request);
        return $grid;
    }

    /** Opens a page with the paginator's own action and returns the shown IDs. */
    private function idsOnPage(GridField $grid, int $page): array
    {
        $grid->getConfig()->getComponentByType(GridFieldPaginator::class)->handleAction($grid, 'paginate', $page, []);
        return $grid->getManipulatedList()->column('ID');
    }

    /** The pages contain the newest 200 runs, each exactly once and in order. */
    public function testPagesCoverTheNewestRunsOnce(): void
    {
        $grid = $this->historyGrid();
        $shown = [];
        for ($page = 1; $page <= 10; $page++) {
            $ids = $this->idsOnPage($grid, $page);
            self::assertCount(20, $ids, 'page ' . $page);
            $shown = [...$shown, ...$ids];
        }
        $expected = ScheduledJobRun::get()->sort('ID', 'DESC')->limit(200)->column('ID');
        self::assertSame($expected, $shown);
        self::assertSame(200, $grid->getConfig()->getComponentByType(GridFieldPaginator::class)->getTotalItems());
        // There is no page behind the limit; the paginator returns to the first one.
        self::assertSame(array_slice($expected, 0, 20), $this->idsOnPage($grid, 11));
    }

    /** The pager is rendered below the rows. */
    public function testPagerIsRendered(): void
    {
        $html = (string) $this->historyGrid()->FieldHolder();
        self::assertSame(20, preg_match_all('/<tr[^>]*ss-gridfield-item/', $html));
        self::assertStringContainsString('ss-gridfield-nextpage', $html);
    }

    /** The status filter is paged, too, and starts on its first page. */
    public function testStatusFilterStartsOnTheFirstPage(): void
    {
        $grid = $this->historyGrid();
        $this->idsOnPage($grid, 3);
        $grid->getConfig()->getComponentByType(GridFieldFilter_RunStatus::class)->handleAction(
            $grid,
            GridFieldFilter_RunStatus::ACTION,
            [],
            ['Runs' => [GridFieldFilter_RunStatus::INPUT => JobStatus::FAILURE]]
        );
        $failed = ScheduledJobRun::get()->filter('Status', JobStatus::FAILURE)->sort('ID', 'DESC')->column('ID');
        self::assertSame(array_slice($failed, 0, 20), $grid->getManipulatedList()->column('ID'));
        self::assertSame(array_slice($failed, 20, 20), $this->idsOnPage($grid, 2));
    }
}
