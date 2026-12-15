<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Admins;

use Clesson\Silverstripe\Scheduler\Models\SchedulerConfig;
use SilverStripe\Admin\SingleRecordAdmin;

/**
 * SingleRecordAdmin for managing scheduled jobs and their execution history.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Admins
 */
class SchedulerAdmin extends SingleRecordAdmin
{
    /**
     * @config
     */
    private static string $url_segment = 'scheduler';

    /**
     * @config
     */
    private static string $menu_title = 'Scheduler';

    /**
     * @config
     */
    private static float $menu_priority = -1.1;

    /**
     * @config
     */
    private static string $menu_icon_class = 'font-icon-clock';

    /**
     * @config
     */
    private static string $model_class = SchedulerConfig::class;

    /**
     * @config
     */
    private static bool $restrict_to_single_record = true;

    /**
     * @config
     */
    private static bool $allow_new_record = true;
}
