<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Archive;

use BVP\Scraper\Archive\DateBasedArchivePolicy;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class DateBasedArchivePolicyTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private DateBasedArchivePolicy $policy;

    #[\Override]
    protected function setUp(): void
    {
        $this->policy = new DateBasedArchivePolicy('Asia/Tokyo');
    }

    public function testPastDateIsArchivable(): void
    {
        $this->assertTrue($this->policy->isArchivable(PageKey::forRace(Carbon::now('Asia/Tokyo')->subDay(), Page::Raceresult, 24, 1)));
    }

    public function testTodayIsNotArchivable(): void
    {
        $this->assertFalse($this->policy->isArchivable(PageKey::forStadiumIndex(Carbon::now('Asia/Tokyo'))));
    }

    public function testFutureDateIsNotArchivable(): void
    {
        $this->assertFalse($this->policy->isArchivable(PageKey::forRace(Carbon::now('Asia/Tokyo')->addDay(), Page::Racelist, 24, 1)));
    }
}
