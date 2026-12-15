<?php

declare(strict_types=1);

namespace BVP\Scraper;

use BVP\Scraper\Archive\ArchivePolicyInterface;
use BVP\Scraper\Archive\DateBasedArchivePolicy;
use BVP\Scraper\Archive\FilesystemPageArchive;
use BVP\Scraper\Archive\PageArchiveInterface;
use BVP\Scraper\Archive\PageFetcher;
use BVP\Scraper\Factories\HttpBrowserFactory;
use BVP\Scraper\RateLimiting\RateLimiterInterface;
use BVP\Scraper\RateLimiting\ThrottleRateLimiter;
use BVP\Scraper\Retry\RetryPolicy;
use BVP\Scraper\Scrapers\OddsScraper;
use BVP\Scraper\Scrapers\PreviewScraper;
use BVP\Scraper\Scrapers\ProgramScraper;
use BVP\Scraper\Scrapers\ResultScraper;
use BVP\Scraper\Scrapers\StadiumScraper;
use BVP\Scraper\Validators\Validator;
use Carbon\CarbonImmutable as Carbon;
use Carbon\CarbonInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\BrowserKit\HttpBrowser;

/**
 * Instance-based entry point: every dependency (HttpBrowser, rate limiter,
 * page archive, archive policy, retry policy, logger) is scoped to the
 * constructed instance, so multiple instances (e.g. one per proxy/worker)
 * never share pacing state. There is deliberately no static singleton facade — construct
 * as many instances as your use case needs.
 *
 * This class scrapes one race at a time. Bulk fan-out over a stadium/race
 * grid lives in {@see BatchScraper}, which wraps an instance of this one.
 *
 * @author shimomo
 */
final class Scraper
{
    /**
     * @var \Symfony\Component\BrowserKit\HttpBrowser
     */
    private readonly HttpBrowser $httpBrowser;

    /**
     * @var \BVP\Scraper\Scrapers\ResultScraper
     */
    private readonly ResultScraper $resultScraper;

    /**
     * @var \BVP\Scraper\Scrapers\StadiumScraper
     */
    private readonly StadiumScraper $stadiumScraper;

    /**
     * @var \BVP\Scraper\Scrapers\ProgramScraper
     */
    private readonly ProgramScraper $programScraper;

    /**
     * @var \BVP\Scraper\Scrapers\PreviewScraper
     */
    private readonly PreviewScraper $previewScraper;

    /**
     * @var \BVP\Scraper\Scrapers\OddsScraper
     */
    private readonly OddsScraper $oddsScraper;

    /**
     * @param ?\Symfony\Component\BrowserKit\HttpBrowser $httpBrowser
     * @param \BVP\Scraper\RateLimiting\RateLimiterInterface $rateLimiter
     * @param ?\BVP\Scraper\Archive\PageArchiveInterface $archive
     * @param \BVP\Scraper\Archive\ArchivePolicyInterface $archivePolicy
     * @param \BVP\Scraper\Retry\RetryPolicy $retryPolicy
     * @param \Psr\Log\LoggerInterface $logger
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    public function __construct(
        ?HttpBrowser $httpBrowser = null,
        private readonly RateLimiterInterface $rateLimiter = new ThrottleRateLimiter(),
        ?PageArchiveInterface $archive = null,
        ArchivePolicyInterface $archivePolicy = new DateBasedArchivePolicy(),
        private readonly RetryPolicy $retryPolicy = new RetryPolicy(),
        LoggerInterface $logger = new NullLogger(),
    ) {
        $this->httpBrowser = $httpBrowser ?? HttpBrowserFactory::create();

        $pageFetcher = new PageFetcher(
            $this->httpBrowser,
            $this->rateLimiter,
            $archive ?? new FilesystemPageArchive(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bvp-scraper-archive'),
            $archivePolicy,
            $logger,
        );

        $this->resultScraper = new ResultScraper($pageFetcher);
        $this->stadiumScraper = new StadiumScraper($pageFetcher);
        $this->programScraper = new ProgramScraper($pageFetcher);
        $this->previewScraper = new PreviewScraper($pageFetcher);
        $this->oddsScraper = new OddsScraper($pageFetcher);
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeOdds(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        Validator::validateStadiumNumber($stadiumNumber);
        Validator::validateRaceNumber($raceNumber);

        $parsedDate = Carbon::parse($date);

        return $this->retryPolicy->run(
            fn(): array => $this->oddsScraper->scrape($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh),
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeWin(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeWin(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapePlace(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapePlace(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeSingle(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeSingle(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeExacta(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeExacta(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeQuinella(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeQuinella(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeQuinellaPlace(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeQuinellaPlace(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapePair(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapePair(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeTrifecta(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeTrifecta(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeTrio(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeTrio(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeTriple(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        return $this->scrapeOddsBetType(
            $date,
            $stadiumNumber,
            $raceNumber,
            $this->oddsScraper->scrapeTriple(...),
            $forceRefresh,
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param callable(CarbonInterface, int<1, 24>, int<1, 12>, bool): array<non-empty-string, mixed> $fetch
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    private function scrapeOddsBetType(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        callable $fetch,
        bool $forceRefresh = false,
    ): array {
        Validator::validateStadiumNumber($stadiumNumber);
        Validator::validateRaceNumber($raceNumber);

        $parsedDate = Carbon::parse($date);

        return $this->retryPolicy->run(
            fn(): array => $fetch($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh),
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapePreview(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        Validator::validateStadiumNumber($stadiumNumber);
        Validator::validateRaceNumber($raceNumber);

        $parsedDate = Carbon::parse($date);

        return $this->retryPolicy->run(
            fn(): array => $this->previewScraper->scrape($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh),
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeProgram(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        Validator::validateStadiumNumber($stadiumNumber);
        Validator::validateRaceNumber($raceNumber);

        $parsedDate = Carbon::parse($date);

        return $this->retryPolicy->run(
            fn(): array => $this->programScraper->scrape($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh),
        );
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param bool $forceRefresh
     * @return array<int<1, 24>, non-empty-string>
     */
    public function scrapeStadium(CarbonInterface|string $date, bool $forceRefresh = false): array
    {
        $parsedDate = Carbon::parse($date);

        /** @var array<int<1, 24>, non-empty-string> */
        return $this->retryPolicy->run(fn(): array => $this->stadiumScraper->scrape($parsedDate, $forceRefresh));
    }

    /**
     * @param \Carbon\CarbonInterface|non-empty-string $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    public function scrapeResult(
        CarbonInterface|string $date,
        int $stadiumNumber,
        int $raceNumber,
        bool $forceRefresh = false,
    ): array {
        Validator::validateStadiumNumber($stadiumNumber);
        Validator::validateRaceNumber($raceNumber);

        $parsedDate = Carbon::parse($date);

        return $this->retryPolicy->run(
            fn(): array => $this->resultScraper->scrape($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh),
        );
    }
}
