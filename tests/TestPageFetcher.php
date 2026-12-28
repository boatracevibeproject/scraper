<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\DateBasedArchivePolicy;
use BVP\Scraper\Archive\NullPageArchive;
use BVP\Scraper\Archive\PageArchiveInterface;
use BVP\Scraper\Archive\PageFetcher;
use BVP\Scraper\RateLimiting\RateLimiterInterface;
use BVP\Scraper\Retry\RetryPolicy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds a PageFetcher that reads the pages saved under tests/fixtures, so
 * that a scraper test only has to say which fixture (if any) it wants.
 *
 * @author shimomo
 */
final class TestPageFetcher
{
    /**
     * @psalm-param ?non-empty-string $fixture
     *
     * @param ?string $fixture
     * @param ?\BVP\Scraper\Archive\PageArchiveInterface $archive
     * @param ?\BVP\Scraper\RateLimiting\RateLimiterInterface $rateLimiter
     * @param ?\Psr\Log\LoggerInterface $logger
     * @param ?int $requestCount Incremented by one for every request sent.
     * @return \BVP\Scraper\Archive\PageFetcher
     */
    public static function create(
        ?string $fixture = null,
        ?PageArchiveInterface $archive = null,
        ?RateLimiterInterface $rateLimiter = null,
        ?LoggerInterface $logger = null,
        ?int &$requestCount = null,
    ): PageFetcher {
        return new PageFetcher(
            MockBrowser::create($fixture, $requestCount),
            $rateLimiter ?? new SpyRateLimiter(),
            $archive ?? new NullPageArchive(),
            new DateBasedArchivePolicy(),
            new RetryPolicy(maxAttempts: 1, retryDelaySeconds: 0),
            $logger ?? new NullLogger(),
        );
    }
}
