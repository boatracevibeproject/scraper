<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\FilesystemPageArchive;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\Scraper;
use BVP\Scraper\Tests\Scrapers\ResultScraperDataProvider;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the forceRefresh escape hatch used for the rare case where
 * boatrace.jp corrects an already-finalized past race: a normal call must
 * keep trusting the archived page, while forceRefresh must fetch live and
 * overwrite the archived page for subsequent normal calls.
 *
 * @author shimomo
 */
final class ForceRefreshTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private string $root;

    /**
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    /**
     * @return void
     */
    public function testForceRefreshFetchesAgainAndOverwritesTheArchivedPage(): void
    {
        $archive = new FilesystemPageArchive($this->root = sys_get_temp_dir() . '/bvp-scraper-force-refresh-test-' . uniqid());
        $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1);
        $archive->put($key, (string) file_get_contents(__DIR__ . '/fixtures/raceresult-20260729-17-11.html'));
        $scraper = new Scraper(httpBrowser: MockBrowser::create(), rateLimiter: new SpyRateLimiter(), archive: $archive);
        [$date, $stadiumNumber, $raceNumber] = ResultScraperDataProvider::scrapeProvider()[0]['arguments'];
        $correct = ResultScraperDataProvider::scrapeProvider()[0]['expected'];

        $this->assertNotSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber), 'A normal call must trust the archived page.');
        $this->assertSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber, forceRefresh: true));
        $this->assertSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber));
        $this->assertSame((string) file_get_contents(__DIR__ . '/fixtures/raceresult-20170331-24-1.html'), $archive->get($key));
    }
}
