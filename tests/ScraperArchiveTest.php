<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\FilesystemPageArchive;
use BVP\Scraper\Archive\PageArchiveException;
use BVP\Scraper\Archive\PageArchiveInterface;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\RateLimiting\RateLimiterInterface;
use BVP\Scraper\Retry\RetryPolicy;
use BVP\Scraper\Scraper;
use BVP\Scraper\Tests\Scrapers\OddsScraperDataProvider;
use BVP\Scraper\Tests\Scrapers\PreviewScraperDataProvider;
use BVP\Scraper\Tests\Scrapers\ProgramScraperDataProvider;
use BVP\Scraper\Tests\Scrapers\ResultScraperDataProvider;
use BVP\Scraper\Tests\Scrapers\StadiumScraperDataProvider;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Covers how Scraper behaves on top of the page archive: what is read from
 * it, what is written to it, and that a parse from an archived page is
 * indistinguishable from a parse of a live one.
 *
 * @psalm-import-type RaceArguments from \BVP\Scraper\Tests\ScraperPsalmType
 * @psalm-import-type RaceExpected from \BVP\Scraper\Tests\ScraperPsalmType
 * @psalm-import-type RaceStadiumNumber from \BVP\Scraper\Tests\ScraperPsalmType
 *
 * @author shimomo
 */
final class ScraperArchiveTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     *
     * @var string
     */
    private string $root;

    /**
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/bvp-scraper-archive-test-' . uniqid();
    }

    /**
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TemporaryDirectory::remove($this->root);
    }

    /**
     * @return void
     */
    public function testSecondCallForAPastRaceReadsTheArchive(): void
    {
        $limiter = new SpyRateLimiter();
        $scraper = $this->scraper($requests, $limiter);
        ['arguments' => $arguments, 'expected' => $expected] = ResultScraperDataProvider::scrapeProvider()[0];

        $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
        $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
        $this->assertSame(1, $requests);
        $this->assertSame(1, $limiter->calls);
    }

    /**
     * @return void
     */
    public function testTodaysRaceIsFetchedEveryTimeAndNeverArchived(): void
    {
        Carbon::setTestNow(Carbon::parse('2017-03-31 12:00:00', 'Asia/Tokyo'));
        $scraper = $this->scraper($requests);

        $scraper->scrapeResult('2017-03-31', 24, 1);
        $scraper->scrapeResult('2017-03-31', 24, 1);

        $this->assertSame(2, $requests);
        $this->assertFileDoesNotExist($this->root . '/2017/03/31/24/01/raceresult.html.gz');
    }

    /**
     * @psalm-suppress RedundantConditionGivenDocblockType
     *
     * @return void
     */
    public function testOddsArchiveEveryPageAndShareThemAcrossMethods(): void
    {
        $scraper = $this->scraper($requests);

        $scraper->scrapeOdds('2017-03-31', 24, 1);
        $this->assertSame(5, $requests);

        foreach (['odds3t', 'odds3f', 'odds2tf', 'oddsk', 'oddstf'] as $page) {
            $this->assertFileExists($this->root . "/2017/03/31/24/01/{$page}.html.gz");
        }

        $scraper->scrapeWin('2017-03-31', 24, 1);
        $scraper->scrapePlace('2017-03-31', 24, 1);
        $scraper->scrapeTrifecta('2017-03-31', 24, 1);
        $scraper->scrapePair('2017-03-31', 24, 1);
        $this->assertSame(5, $requests);
    }

    /**
     * @psalm-suppress RedundantCondition
     *
     * @return void
     */
    public function testRetryReusesPagesArchivedByTheFailedAttempt(): void
    {
        $requests = 0;
        $failed = false;

        $httpBrowser = new HttpBrowser(new MockHttpClient(
            static function (string $method, string $url) use (&$requests, &$failed): MockResponse {
                $requests++;

                if (!$failed && str_contains($url, '/odds2tf?')) {
                    $failed = true;

                    return new MockResponse('<html><body>ただいまメンテナンス中です</body></html>');
                }

                return new MockResponse((string) file_get_contents(MockBrowser::fixturePath($url)));
            }
        ));

        $scraper = new Scraper(
            httpBrowser: $httpBrowser,
            rateLimiter: new SpyRateLimiter(),
            archive: new FilesystemPageArchive($this->root),
            retryPolicy: new RetryPolicy(maxAttempts: 2, retryDelaySeconds: 0),
        );

        $this->assertSame(
            OddsScraperDataProvider::scrapeProvider()[0]['expected'],
            $scraper->scrapeOdds('2017-03-31', 24, 1),
        );
        $this->assertSame(6, $requests);
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(ProgramScraperDataProvider::class, 'scrapeProvider')]
    public function testArchivedProgramPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
    {
        $this->assertArchivedMatchesLive(
            fn(Scraper $scraper): array => $scraper->scrapeProgram(...$arguments),
            $expected,
        );
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(PreviewScraperDataProvider::class, 'scrapeProvider')]
    public function testArchivedPreviewPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
    {
        $this->assertArchivedMatchesLive(
            fn(Scraper $scraper): array => $scraper->scrapePreview(...$arguments),
            $expected,
        );
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(ResultScraperDataProvider::class, 'scrapeProvider')]
    public function testArchivedResultPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
    {
        $this->assertArchivedMatchesLive(
            fn(Scraper $scraper): array => $scraper->scrapeResult(...$arguments),
            $expected,
        );
    }

    /**
     * @psalm-param RaceArguments $arguments
     * @psalm-param RaceExpected $expected
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(OddsScraperDataProvider::class, 'scrapeProvider')]
    public function testArchivedOddsPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
    {
        $this->assertArchivedMatchesLive(
            fn(Scraper $scraper): array => $scraper->scrapeOdds(...$arguments),
            $expected,
        );
    }

    /**
     * @psalm-param array{\Carbon\CarbonInterface} $arguments
     * @psalm-param array<RaceStadiumNumber, non-empty-string> $expected
     *
     * @param array $arguments
     * @param array $expected
     * @return void
     */
    #[DataProviderExternal(StadiumScraperDataProvider::class, 'scrapeStadiumsProvider')]
    public function testArchivedStadiumPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
    {
        $this->assertArchivedMatchesLive(
            fn(Scraper $scraper): array => $scraper->scrapeStadium(...$arguments),
            $expected,
        );
    }

    /**
     * @return void
     */
    public function testWarnsAndStillReturnsWhenTheArchiveCannotWrite(): void
    {
        $logger = new SpyLogger();
        $archive = new class implements PageArchiveInterface {
            /**
             * @param \BVP\Scraper\Archive\PageKey $key
             * @return ?string
             */
            #[\Override]
            public function get(PageKey $key): ?string
            {
                return null;
            }

            /**
             * @param \BVP\Scraper\Archive\PageKey $key
             * @param string $html
             * @return void
             */
            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                throw new PageArchiveException('disk full');
            }
        };

        $scraper = new Scraper(
            httpBrowser: MockBrowser::create(),
            rateLimiter: new SpyRateLimiter(),
            archive: $archive,
            logger: $logger,
        );
        ['arguments' => $arguments, 'expected' => $expected] = ResultScraperDataProvider::scrapeProvider()[0];

        $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
        $this->assertCount(1, $logger->records);
    }

    /**
     * @return void
     */
    public function testRejectsTheRemovedCacheArgument(): void
    {
        $this->expectException(\Error::class);

        $arguments = ['cache' => null];

        /** @psalm-suppress InvalidNamedArgument */
        new Scraper(...$arguments);
    }

    /**
     * @return void
     */
    public function testDefaultsToAnArchiveOfTheUsersOwnUnderTheSystemTempDirectory(): void
    {
        new Scraper(httpBrowser: MockBrowser::create());

        $probe = (string) tempnam(sys_get_temp_dir(), 'bvp-scraper-test-');
        $userId = (int) fileowner($probe);
        unlink($probe);

        $this->assertDirectoryExists(sys_get_temp_dir() . '/bvp-scraper-archive-' . $userId);
    }

    /**
     * @param callable(Scraper): array<array-key, mixed> $call
     * @param array<array-key, mixed> $expected
     * @return void
     */
    private function assertArchivedMatchesLive(callable $call, array $expected): void
    {
        $live = new Scraper(
            httpBrowser: MockBrowser::create(),
            rateLimiter: new SpyRateLimiter(),
            archive: new FilesystemPageArchive($this->root),
        );
        $this->assertSame($expected, $call($live));

        $offline = new Scraper(
            httpBrowser: MockBrowser::create(null, $offlineRequests),
            rateLimiter: new SpyRateLimiter(),
            archive: new FilesystemPageArchive($this->root),
        );
        $this->assertSame($expected, $call($offline));
        $this->assertSame(0, $offlineRequests);
    }

    /**
     * @param ?int $requests
     * @param \BVP\Scraper\RateLimiting\RateLimiterInterface $limiter
     * @param int $attempts
     * @return \BVP\Scraper\Scraper
     */
    private function scraper(
        ?int &$requests,
        RateLimiterInterface $limiter = new SpyRateLimiter(),
        int $attempts = 1,
    ): Scraper {
        return new Scraper(
            httpBrowser: MockBrowser::create(null, $requests),
            rateLimiter: $limiter,
            archive: new FilesystemPageArchive($this->root),
            retryPolicy: new RetryPolicy(maxAttempts: $attempts, retryDelaySeconds: 0),
        );
    }
}
