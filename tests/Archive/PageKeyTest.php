<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Archive;

use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use Carbon\CarbonImmutable as Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class PageKeyTest extends TestCase
{
    public function testBuildsTheRaceUrlFromThePageName(): void
    {
        $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1);
        $this->assertSame('https://www.boatrace.jp/owpc/pc/race/raceresult?hd=20170331&jcd=24&rno=1', $key->url('https://www.boatrace.jp'));
    }

    public function testPadsTheStadiumNumberInTheUrl(): void
    {
        $key = PageKey::forRace(Carbon::parse('2019-10-14'), Page::Odds3t, 2, 1);
        $this->assertSame('https://www.boatrace.jp/owpc/pc/race/odds3t?hd=20191014&jcd=02&rno=1', $key->url('https://www.boatrace.jp'));
    }

    public function testBuildsTheStadiumIndexUrl(): void
    {
        $key = PageKey::forStadiumIndex(Carbon::parse('2017-03-31'));
        $this->assertSame('https://www.boatrace.jp/owpc/pc/race/index?hd=20170331', $key->url('https://www.boatrace.jp'));
    }

    public function testRejectsTheIndexPageForARace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PageKey::forRace(Carbon::parse('2017-03-31'), Page::Index, 24, 1);
    }

    public function testDescribesItselfForLogs(): void
    {
        $this->assertSame('2017-03-31 stadium 24 race 1 raceresult', PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1)->describe());
        $this->assertSame('2017-03-31 index', PageKey::forStadiumIndex(Carbon::parse('2017-03-31'))->describe());
    }

    public function testExposesItsValuesAsLogContext(): void
    {
        $this->assertSame(
            ['date' => '2017-03-31', 'page' => 'raceresult', 'stadium_number' => 24, 'race_number' => 1],
            PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1)->toContext(),
        );
        $this->assertSame(
            ['date' => '2017-03-31', 'page' => 'index', 'stadium_number' => null, 'race_number' => null],
            PageKey::forStadiumIndex(Carbon::parse('2017-03-31'))->toContext(),
        );
    }
}
