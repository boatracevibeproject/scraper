<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\NullPageArchive;
use BVP\Scraper\Retry\RetryPolicy;
use BVP\Scraper\Scraper;
use BVP\Scraper\Tests\Scrapers\OddsScraperDataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A full set of odds is spread over five pages. Nothing is archived here, as
 * for a race of today, so a page that was fetched already is only kept if the
 * retry leaves it alone.
 *
 * @author shimomo
 */
final class ScraperRetryTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $pages = [];

    public function testRetriesOnlyThePageThatFailed(): void
    {
        $limiter = new SpyRateLimiter();

        $this->assertSame(
            OddsScraperDataProvider::scrapeProvider()[0]['expected'],
            $this->scraper(['oddstf' => 2], 3, $limiter)->scrapeOdds('2017-03-31', 24, 1),
        );
        $this->assertSame(['odds3t', 'odds3f', 'odds2tf', 'oddsk', 'oddstf', 'oddstf', 'oddstf'], $this->pages);
        $this->assertSame(7, $limiter->calls);
    }

    public function testGivesEachPageItsOwnAttempts(): void
    {
        $this->scraper(['odds3t' => 1, 'odds3f' => 1, 'oddstf' => 1], 2)->scrapeOdds('2017-03-31', 24, 1);

        $this->assertSame(
            ['odds3t', 'odds3t', 'odds3f', 'odds3f', 'odds2tf', 'oddsk', 'oddstf', 'oddstf'],
            $this->pages,
        );
    }

    public function testGivesUpOnceAPageHasUsedUpItsAttempts(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->scraper(['odds3f' => 99], 3)->scrapeOdds('2017-03-31', 24, 1);
        } finally {
            $this->assertSame(['odds3t', 'odds3f', 'odds3f', 'odds3f'], $this->pages);
        }
    }

    /**
     * @param array<string, int> $failures How many times each page fails before it answers.
     * @param int $maxAttempts
     * @param \BVP\Scraper\Tests\SpyRateLimiter $limiter
     * @return \BVP\Scraper\Scraper
     */
    private function scraper(array $failures, int $maxAttempts, SpyRateLimiter $limiter = new SpyRateLimiter()): Scraper
    {
        return new Scraper(
            httpBrowser: new HttpBrowser(new MockHttpClient(
                function (string $method, string $url) use (&$failures): MockResponse {
                    $page = basename((string) parse_url($url, PHP_URL_PATH));
                    $this->pages[] = $page;

                    if (($failures[$page] ?? 0) > 0) {
                        $failures[$page]--;

                        return new MockResponse('<html><body>ただいまメンテナンス中です</body></html>');
                    }

                    return new MockResponse((string) file_get_contents(MockBrowser::fixturePath($url)));
                }
            )),
            rateLimiter: $limiter,
            archive: new NullPageArchive(),
            retryPolicy: new RetryPolicy(maxAttempts: $maxAttempts, retryDelaySeconds: 0),
        );
    }
}
