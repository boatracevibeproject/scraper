<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Scrapers;

use BVP\Scraper\Scrapers\OddsScraper;
use BVP\Scraper\Tests\SpyRateLimiter;
use BVP\Scraper\Tests\TestPageFetcher;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * @psalm-import-type RaceArguments from \BVP\Scraper\Tests\ScraperPsalmType
 * @psalm-import-type RaceExpected from \BVP\Scraper\Tests\ScraperPsalmType
 *
 * @author shimomo
 */
final class OddsScraperTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     * @psalm-var \BVP\Scraper\Scrapers\OddsScraper
     *
     * @var \BVP\Scraper\Scrapers\OddsScraper
     */
    protected OddsScraper $scraper;

    /**
     * @psalm-return void
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->scraper = new OddsScraper(TestPageFetcher::create());
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     * @psalm-return void
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(OddsScraperDataProvider::class, 'scrapeProvider')]
    public function testScrape(array $arguments, array $expected): void
    {
        $this->assertSame($expected, $this->scraper->scrape(...$arguments));
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     * @psalm-return void
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(OddsScraperDataProvider::class, 'scrapeSingleProvider')]
    public function testScrapeSingle(array $arguments, array $expected): void
    {
        $this->assertSame($expected, $this->scraper->scrapeSingle(...$arguments));
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     * @psalm-return void
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(OddsScraperDataProvider::class, 'scrapePairProvider')]
    public function testScrapePair(array $arguments, array $expected): void
    {
        $this->assertSame($expected, $this->scraper->scrapePair(...$arguments));
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     * @psalm-return void
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(OddsScraperDataProvider::class, 'scrapeTripleProvider')]
    public function testScrapeTriple(array $arguments, array $expected): void
    {
        $this->assertSame($expected, $this->scraper->scrapeTriple(...$arguments));
    }

    /**
     * @psalm-suppress DocblockTypeContradiction Psalm narrows the spy's counters after the first assertion, but the scraper calls move them.
     * @psalm-return void
     *
     * @return void
     */
    public function testThrottlesOncePerPage(): void
    {
        $limiter = new SpyRateLimiter();
        $scraper = new OddsScraper(TestPageFetcher::create(rateLimiter: $limiter, requestCount: $requests));
        $date = Carbon::parse('2017-03-31');

        $scraper->scrape($date, 24, 1);
        $this->assertSame(5, $limiter->calls);
        $this->assertSame(5, $requests);

        $scraper->scrapeTriple($date, 24, 1);
        $scraper->scrapePair($date, 24, 1);
        $scraper->scrapeSingle($date, 24, 1);
        $this->assertSame(10, $limiter->calls);
        $this->assertSame(10, $requests);
    }
}
