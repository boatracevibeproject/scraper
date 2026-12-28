<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Archive;

use BVP\Scraper\Archive\DateBasedArchivePolicy;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageArchiveException;
use BVP\Scraper\Archive\PageArchiveInterface;
use BVP\Scraper\Archive\PageFetcher;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\Retry\RetryPolicy;
use BVP\Scraper\Tests\InMemoryPageArchive;
use BVP\Scraper\Tests\SpyLogger;
use BVP\Scraper\Tests\SpyRateLimiter;
use Carbon\CarbonImmutable as Carbon;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author shimomo
 */
final class PageFetcherTest extends TestCase
{
    private const SKELETON = 'descendant-or-self::body/main/div/div/div';

    private const PAGE = '<html><body><main><div><div><div>出走表</div></div></div></main></body></html>';

    private const BROKEN = '<html><body>ただいまメンテナンス中です</body></html>';

    private const URL = 'https://www.boatrace.jp/owpc/pc/race/racelist?hd=20170331&jcd=24&rno=1';

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private int $requests = 0;

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private SpyRateLimiter $limiter;

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private SpyLogger $logger;

    public function testFetchesAndArchivesAPastPage(): void
    {
        $archive = new InMemoryPageArchive();
        $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
        $this->assertSame(1, $this->requests);
        $this->assertSame(1, $this->limiter->calls);
        $this->assertSame(self::PAGE, $archive->get($this->pastKey()));
    }

    public function testReadsAnArchivedPageWithoutTheNetworkOrTheThrottle(): void
    {
        $archive = new InMemoryPageArchive();
        $archive->put($this->pastKey(), self::PAGE);
        $crawler = $this->fetcher(self::BROKEN, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
        $this->assertSame(0, $this->requests);
        $this->assertSame(0, $this->limiter->calls);
    }

    public function testDoesNotArchiveAPageThatIsNotHttp200(): void
    {
        $archive = new InMemoryPageArchive();
        $logger = new SpyLogger();
        $requests = 0;
        $client = new MockHttpClient(function () use (&$requests): MockResponse {
            $requests++;

            return new MockResponse(self::PAGE, ['http_code' => 503, 'response_headers' => ['content-type' => 'text/html; charset=UTF-8']]);
        });
        $fetcher = new PageFetcher(new HttpBrowser($client), new SpyRateLimiter(), $archive, new DateBasedArchivePolicy(), new RetryPolicy(1, 0), $logger);
        $crawler = $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
        $this->assertNull($archive->get($this->pastKey()));
        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame(LogLevel::WARNING, $record['level']);
        $this->assertStringContainsString('2017-03-31 stadium 24 race 1 racelist', $record['message']);
        $this->assertStringContainsString('HTTP 503', $record['message']);
        $this->assertStringContainsString('an earlier copy is served if one can be read, otherwise the page is fetched again', $record['message']);
        $this->assertSame(['date' => '2017-03-31', 'page' => 'racelist', 'stadium_number' => 24, 'race_number' => 1, 'status_code' => 503], $record['context']);
        $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame(2, $requests);
    }

    public function testWarnsThatTheEarlierCopyIsStillServedWhenARefreshIsNotHttp200(): void
    {
        $archive = new InMemoryPageArchive();
        $archive->put($this->pastKey(), '<html>前の出走表</html>');
        $logger = new SpyLogger();
        $client = new MockHttpClient(new MockResponse(self::PAGE, ['http_code' => 503, 'response_headers' => ['content-type' => 'text/html; charset=UTF-8']]));
        $fetcher = new PageFetcher(new HttpBrowser($client), new SpyRateLimiter(), $archive, new DateBasedArchivePolicy(), new RetryPolicy(1, 0), $logger);
        $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON, forceRefresh: true);
        $this->assertSame('<html>前の出走表</html>', $archive->get($this->pastKey()));
        $this->assertCount(1, $logger->records);
        $message = $logger->records[0]['message'];
        $this->assertStringContainsString('HTTP 503', $message);
        $this->assertStringNotContainsString('otherwise the page is fetched again', $message);
        $this->assertStringContainsString('still served', $message);
    }

    public function testDoesNotPromiseARefetchWhenAnUnreadableCopyIsLeftAndTheResponseIsNotHttp200(): void
    {
        $archive = new class implements PageArchiveInterface {
            #[\Override]
            public function get(PageKey $key): ?string
            {
                throw new PageArchiveException('temporarily unreadable');
            }

            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                throw new LogicException('A page that is not HTTP 200 must not be archived.');
            }
        };
        $logger = new SpyLogger();
        $client = new MockHttpClient(new MockResponse(self::PAGE, ['http_code' => 503, 'response_headers' => ['content-type' => 'text/html; charset=UTF-8']]));
        $fetcher = new PageFetcher(new HttpBrowser($client), new SpyRateLimiter(), $archive, new DateBasedArchivePolicy(), new RetryPolicy(1, 0), $logger);
        $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertCount(2, $logger->records);
        $this->assertStringContainsString('temporarily unreadable', $logger->records[0]['message']);
        $this->assertStringContainsString('HTTP 503', $logger->records[1]['message']);
        $this->assertStringContainsString('an earlier copy is served if one can be read', $logger->records[1]['message']);
    }

    public function testDoesNotWarnAboutANonHttp200PageThatIsNotArchivable(): void
    {
        $logger = new SpyLogger();
        $client = new MockHttpClient(new MockResponse(self::PAGE, ['http_code' => 503, 'response_headers' => ['content-type' => 'text/html; charset=UTF-8']]));
        $fetcher = new PageFetcher(new HttpBrowser($client), new SpyRateLimiter(), new InMemoryPageArchive(), new DateBasedArchivePolicy(), new RetryPolicy(1, 0), $logger);
        $fetcher->fetch(PageKey::forRace(Carbon::now('Asia/Tokyo'), Page::Racelist, 24, 1), self::URL, self::SKELETON);
        $this->assertCount(0, $logger->records);
    }

    public function testNeverArchivesTodaysPage(): void
    {
        $archive = new InMemoryPageArchive();
        $key = PageKey::forRace(Carbon::now('Asia/Tokyo'), Page::Racelist, 24, 1);
        $fetcher = $this->fetcher(self::PAGE, $archive);
        $fetcher->fetch($key, self::URL, self::SKELETON);
        $fetcher->fetch($key, self::URL, self::SKELETON);
        $this->assertSame(2, $this->requests);
        $this->assertNull($archive->get($key));
    }

    public function testForceRefreshFetchesAgainAndOverwrites(): void
    {
        $archive = new InMemoryPageArchive();
        $archive->put($this->pastKey(), '<html><body><main><div><div><div>古い</div></div></div></main></body></html>');
        $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON, forceRefresh: true);
        $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
        $this->assertSame(1, $this->requests);
        $this->assertSame(self::PAGE, $archive->get($this->pastKey()));
    }

    public function testThrowsAndArchivesNothingWhenTheSkeletonIsMissing(): void
    {
        $archive = new InMemoryPageArchive();
        $this->expectException(RuntimeException::class);
        try {
            $this->fetcher(self::BROKEN, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        } finally {
            $this->assertNull($archive->get($this->pastKey()));
        }
    }

    public function testThrowsAndArchivesNothingForAnEmptyBody(): void
    {
        $archive = new InMemoryPageArchive();
        $this->expectException(RuntimeException::class);
        try {
            $this->fetcher('', $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        } finally {
            $this->assertNull($archive->get($this->pastKey()));
        }
    }

    public function testReadsJapaneseTextWhenTheServerOmitsTheCharset(): void
    {
        $archive = new InMemoryPageArchive();
        $fetcher = $this->fetcher(self::PAGE, $archive, ['content-type' => 'text/html']);
        $this->assertSame('出走表', $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->filterXPath(self::SKELETON)->text());
        $this->assertSame('出走表', $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->filterXPath(self::SKELETON)->text());
    }

    public function testBuildsTheSameDocumentFromTheArchiveAsFromTheNetwork(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/../fixtures/racelist-20170331-24-1.html');
        $fetcher = $this->fetcher($html, new InMemoryPageArchive());
        $live = $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->html();
        $archived = $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->html();
        $this->assertSame($live, $archived);
        $this->assertSame(1, $this->requests);
    }

    public function testReturnsThePageAndWarnsWhenTheArchiveCannotWrite(): void
    {
        $archive = new class implements PageArchiveInterface {
            #[\Override]
            public function get(PageKey $key): ?string
            {
                return null;
            }

            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                throw new PageArchiveException('disk full');
            }
        };
        $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
        $this->assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        $this->assertSame(LogLevel::WARNING, $record['level']);
        $this->assertStringContainsString('2017-03-31 stadium 24 race 1 racelist', $record['message']);
        $this->assertStringContainsString('disk full', $record['message']);
        $this->assertStringContainsString('an earlier copy is served if one can be read, otherwise the page is fetched again', $record['message']);
        $this->assertInstanceOf(PageArchiveException::class, $record['context']['exception']);
        unset($record['context']['exception']);
        $this->assertSame(['date' => '2017-03-31', 'page' => 'racelist', 'stadium_number' => 24, 'race_number' => 1], $record['context']);
    }

    public function testWarnsThatTheEarlierCopyIsStillServedWhenARefreshCannotBeArchived(): void
    {
        $archive = new class implements PageArchiveInterface {
            #[\Override]
            public function get(PageKey $key): ?string
            {
                return '<html>前の出走表</html>';
            }

            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                throw new PageArchiveException('disk full');
            }
        };
        $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON, forceRefresh: true);
        $this->assertCount(1, $this->logger->records);
        $message = $this->logger->records[0]['message'];
        $this->assertStringNotContainsString('otherwise the page is fetched again', $message);
        $this->assertStringContainsString('still served', $message);
        $this->assertStringContainsString('forceRefresh', $message);
        $this->assertStringContainsString('disk full', $message);
    }

    public function testFetchesAgainAndWarnsWhenTheArchiveCannotRead(): void
    {
        $archive = new class implements PageArchiveInterface {
            public ?string $stored = null;

            #[\Override]
            public function get(PageKey $key): ?string
            {
                throw new PageArchiveException('corrupt');
            }

            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                $this->stored = $html;
            }
        };
        $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        $this->assertSame(1, $this->requests);
        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString('corrupt', $this->logger->records[0]['message']);
        $this->assertSame(self::PAGE, $archive->stored);
    }

    public function testLetsOtherArchiveFailuresThrough(): void
    {
        $archive = new class implements PageArchiveInterface {
            #[\Override]
            public function get(PageKey $key): ?string
            {
                throw new LogicException('bug');
            }

            #[\Override]
            public function put(PageKey $key, string $html): void
            {
                //
            }
        };
        $this->expectException(LogicException::class);
        try {
            $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
        } finally {
            $this->assertSame(0, $this->requests);
        }
    }

    public function testClearsCookiesBeforeEachRequest(): void
    {
        /** @var list<bool> $sentCookie */
        $sentCookie = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentCookie): MockResponse {
            $hasCookie = false;
            /** @var list<string> $headers */
            $headers = $options['headers'] ?? [];
            foreach ($headers as $header) {
                if (str_starts_with(strtolower($header), 'cookie:')) {
                    $hasCookie = true;
                }
            }
            $sentCookie[] = $hasCookie;

            return new MockResponse(self::PAGE, ['response_headers' => [
                'content-type' => 'text/html; charset=UTF-8',
                'set-cookie' => 'session=abc; path=/',
            ]]);
        });
        $fetcher = new PageFetcher(
            new HttpBrowser($client),
            new SpyRateLimiter(),
            new InMemoryPageArchive(),
            new DateBasedArchivePolicy(),
            new RetryPolicy(1, 0),
            new SpyLogger(),
        );
        $key = PageKey::forRace(Carbon::now('Asia/Tokyo'), Page::Racelist, 24, 1);
        $fetcher->fetch($key, self::URL, self::SKELETON);
        $fetcher->fetch($key, self::URL, self::SKELETON);
        $this->assertSame([false, false], $sentCookie);
    }

    /**
     * @return \BVP\Scraper\Archive\PageKey
     */
    private function pastKey(): PageKey
    {
        return PageKey::forRace(Carbon::parse('2017-03-31'), Page::Racelist, 24, 1);
    }

    /**
     * @param string $body
     * @param \BVP\Scraper\Archive\PageArchiveInterface $archive
     * @param array<string, string> $headers
     * @return \BVP\Scraper\Archive\PageFetcher
     */
    private function fetcher(string $body, PageArchiveInterface $archive, array $headers = ['content-type' => 'text/html; charset=UTF-8']): PageFetcher
    {
        $this->requests = 0;
        $this->limiter = new SpyRateLimiter();
        $this->logger = new SpyLogger();
        $client = new MockHttpClient(function () use ($body, $headers): MockResponse {
            $this->requests++;

            return new MockResponse($body, ['response_headers' => $headers]);
        });

        return new PageFetcher(new HttpBrowser($client), $this->limiter, $archive, new DateBasedArchivePolicy(), new RetryPolicy(1, 0), $this->logger);
    }
}
