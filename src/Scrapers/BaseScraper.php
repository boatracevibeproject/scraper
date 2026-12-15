<?php

declare(strict_types=1);

namespace BVP\Scraper\Scrapers;

use BVP\Scraper\Archive\PageFetcher;
use BVP\Scraper\Archive\PageKey;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @author shimomo
 */
abstract class BaseScraper
{
    /**
     * @var non-empty-string
     */
    protected string $baseUrl = 'https://www.boatrace.jp';

    /**
     * Root container shared by every page this library requests (race list,
     * before-info, odds, race result, and the stadium index). Used both to
     * build each scraper's own field XPaths and, via
     * {@see self::fetchPage()}, as a structural sanity check.
     *
     * @var non-empty-string
     */
    protected string $baseXPath = 'descendant-or-self::body/main/div/div/div';

    /**
     * @param \BVP\Scraper\Archive\PageFetcher $pageFetcher
     */
    public function __construct(protected readonly PageFetcher $pageFetcher)
    {
        //
    }

    /**
     * Gets the page through the fetcher, which throttles, clears the cookies
     * and checks the page skeleton when it goes out to the network.
     *
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param bool $forceRefresh
     * @return \Symfony\Component\DomCrawler\Crawler
     * @throws \RuntimeException
     */
    protected function fetchPage(PageKey $key, bool $forceRefresh = false): Crawler
    {
        return $this->pageFetcher->fetch($key, $key->url($this->baseUrl), $this->baseXPath, $forceRefresh);
    }
}
