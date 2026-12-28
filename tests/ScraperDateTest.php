<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\NullPageArchive;
use BVP\Scraper\BatchScraper;
use BVP\Scraper\Scraper;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * boatrace.jp's days are Japanese days. Between midnight and nine in the
 * morning in Japan it is still the day before in UTC, so a process running in
 * UTC must not read `today` on its own clock.
 *
 * @author shimomo
 */
final class ScraperDateTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     *
     * @var non-empty-string
     */
    private string $timezone;

    /**
     * @var list<string>
     */
    private array $days = [];

    /**
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:00:00', 'Asia/Tokyo'));
    }

    /**
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->timezone);
    }

    /**
     * @psalm-param non-empty-string $date
     *
     * @param string $date
     * @param string $day
     * @return void
     */
    #[DataProvider('dateProvider')]
    public function testReadsAStringOnTheJapaneseClock(string $date, string $day): void
    {
        $response = $this->scraper()->scrapeResult($date, 24, 1);

        $this->assertSame([str_replace('-', '', $day)], $this->days);
        $this->assertSame($day, $response['date']);
    }

    /**
     * @return array<non-empty-string, array{non-empty-string, non-empty-string}>
     */
    public static function dateProvider(): array
    {
        return [
            'today' => ['today', '2026-12-29'],
            'yesterday' => ['yesterday', '2026-12-28'],
            'a plain date' => ['2025-01-01', '2025-01-01'],
        ];
    }

    public function testBatchReadsAStringOnTheJapaneseClock(): void
    {
        (new BatchScraper($this->scraper()))->scrapeResult('today', [24], [1]);

        $this->assertSame(['20261229', '20261229'], $this->days);
    }

    /**
     * An instance already says which day it means, in its own timezone, so its
     * day is taken as it is rather than moved to the Japanese one.
     */
    public function testKeepsTheDayOfAnInstance(): void
    {
        $this->scraper()->scrapeResult(Carbon::parse('2025-01-01 20:00:00', 'UTC'), 24, 1);

        $this->assertSame(['20250101'], $this->days);
    }

    /**
     * @return \BVP\Scraper\Scraper
     */
    private function scraper(): Scraper
    {
        return new Scraper(
            httpBrowser: new HttpBrowser(new MockHttpClient(function (string $method, string $url): MockResponse {
                $this->days[] = preg_match('/[?&]hd=(\d{8})/', $url, $matches) ? $matches[1] : '';
                $fixture = str_contains($url, '/index?') ? 'index-20170331.html' : 'raceresult-20170331-24-1.html';

                return new MockResponse((string) file_get_contents(__DIR__ . '/fixtures/' . $fixture));
            })),
            rateLimiter: new SpyRateLimiter(),
            archive: new NullPageArchive(),
        );
    }
}
