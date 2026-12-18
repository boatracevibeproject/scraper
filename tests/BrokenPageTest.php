<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\FilesystemPageArchive;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\Retry\RetryPolicy;
use BVP\Scraper\Scraper;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Regression test for the archive-poisoning concern: when boatrace.jp returns
 * a page without its usual skeleton (maintenance/error page on a different
 * template), the scrape must raise instead of silently archiving garbage.
 *
 * @author shimomo
 */
final class BrokenPageTest extends TestCase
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

    public function testScrapeResultThrowsAndArchivesNothingWhenThePageIsBroken(): void
    {
        $archive = new FilesystemPageArchive($this->root = sys_get_temp_dir() . '/bvp-scraper-broken-page-test-' . uniqid());

        $brokenHtml = '<html><body>ただいまメンテナンス中です</body></html>';
        $httpBrowser = new HttpBrowser(new MockHttpClient(new MockResponse($brokenHtml)));

        $scraper = new Scraper(
            httpBrowser: $httpBrowser,
            archive: $archive,
            retryPolicy: new RetryPolicy(maxAttempts: 1, retryDelaySeconds: 0),
        );

        $date = Carbon::parse('2017-03-31');
        $stadiumNumber = 24;
        $raceNumber = 1;
        $key = PageKey::forRace($date, Page::Raceresult, $stadiumNumber, $raceNumber);

        $this->expectException(RuntimeException::class);

        try {
            $scraper->scrapeResult($date, $stadiumNumber, $raceNumber);
        } finally {
            $this->assertNull($archive->get($key), 'A broken page must not be archived.');
        }
    }
}
