<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\Scheduler\Tests;

use Clesson\Silverstripe\Scheduler\Services\CronDescriber;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;

/**
 * Covers the plain-language descriptions of cron expressions.
 *
 * @package Clesson\Silverstripe\Scheduler
 * @subpackage Tests
 */
class CronDescriberTest extends SapphireTest
{
    /** Uses the English defaults so the expectations do not depend on the site locale. */
    protected function setUp(): void
    {
        parent::setUp();
        i18n::set_locale('en_US');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function expressions(): array
    {
        return [
            'every minute' => ['* * * * *', 'every minute'],
            'every 5 minutes' => ['*/5 * * * *', 'every 5 minutes'],
            'hourly' => ['0 * * * *', 'hourly on the hour'],
            'hourly at minute' => ['15 * * * *', 'hourly at :15'],
            'every 2 hours' => ['30 */2 * * *', 'every 2 hours at :30'],
            'daily' => ['0 2 * * *', 'daily at 02:00'],
            'twice daily' => ['5 2,14 * * *', 'daily at 02:05, 14:05'],
            'weekdays range' => ['30 6 * * 1-5', 'Mon–Fri at 06:30'],
            'weekday list' => ['0 8 * * 1,3', 'Mon, Wed at 08:00'],
            'sunday as 7' => ['0 8 * * 6,7', 'Sat, Sun at 08:00'],
            'all weekdays' => ['0 8 * * 0-6', 'daily at 08:00'],
            'monthly' => ['0 3 1 * *', 'monthly on day 1 at 03:00'],
            'unsupported month' => ['0 3 1 6 *', '0 3 1 6 *'],
            'unsupported step' => ['0 3 */2 * *', '0 3 */2 * *'],
            'invalid' => ['not a cron', 'not a cron'],
        ];
    }

    /** Each expression is described or, if unsupported, returned unchanged. */
    #[DataProvider('expressions')]
    public function testDescribe(string $expression, string $expected): void
    {
        self::assertSame($expected, CronDescriber::create()->describe($expression));
    }
}
