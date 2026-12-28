<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

use BVP\Scraper\RateLimiting\RateLimiterInterface;
use BVP\Scraper\Retry\RetryPolicy;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Hands out a page from the archive when it was saved before, and otherwise
 * waits its turn, fetches it from boatrace.jp and saves it for next time.
 * Only the pages the policy calls settled are read from or written to the
 * archive. A failed fetch is retried here, page by page, so that a scrape
 * spread over several pages never fetches again the ones it already has.
 *
 * @author shimomo
 */
final class PageFetcher
{
    /**
     * @param \Symfony\Component\BrowserKit\HttpBrowser $httpBrowser
     * @param \BVP\Scraper\RateLimiting\RateLimiterInterface $rateLimiter
     * @param \BVP\Scraper\Archive\PageArchiveInterface $archive
     * @param \BVP\Scraper\Archive\ArchivePolicyInterface $archivePolicy
     * @param \BVP\Scraper\Retry\RetryPolicy $retryPolicy
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        private readonly HttpBrowser $httpBrowser,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly PageArchiveInterface $archive,
        private readonly ArchivePolicyInterface $archivePolicy,
        private readonly RetryPolicy $retryPolicy,
        private readonly LoggerInterface $logger,
    ) {
        //
    }

    /**
     * Returns the page, from the archive when it can, from the network
     * otherwise. When the attempts at the network are used up, the exception
     * propagates before anything is written to the archive. A response that
     * has the skeleton but is not HTTP 200 is returned as is, but not saved,
     * and a warning is logged.
     *
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param string $url
     * @param string $skeletonXPath
     * @param bool $forceRefresh
     * @return \Symfony\Component\DomCrawler\Crawler
     * @throws \RuntimeException
     */
    public function fetch(PageKey $key, string $url, string $skeletonXPath, bool $forceRefresh = false): Crawler
    {
        $archivable = $this->archivePolicy->isArchivable($key);

        if ($archivable && !$forceRefresh) {
            $html = $this->read($key);

            if ($html !== null) {
                return $this->createCrawler($html, $url);
            }
        }

        $crawler = $this->retryPolicy->run(fn(): Crawler => $this->request($url, $skeletonXPath));

        if ($archivable) {
            $response = $this->httpBrowser->getInternalResponse();
            $statusCode = $response->getStatusCode();

            if ($statusCode === 200) {
                $this->write($key, $response->getContent(), $forceRefresh);
            } else {
                $this->warnNotArchived($key, $statusCode, $forceRefresh);
            }
        }

        return $crawler;
    }

    /**
     * Waits its turn and makes one attempt at the page. The page is checked
     * for boatrace.jp's basic page skeleton: Symfony's HttpBrowser never
     * throws on non-2xx responses, so without this check a maintenance/error
     * page (a different template entirely) would silently parse into an
     * all-null result — for a past date, that garbage would then be archived
     * forever. Throwing \RuntimeException here lets RetryPolicy retry it.
     *
     * @param string $url
     * @param string $skeletonXPath
     * @return \Symfony\Component\DomCrawler\Crawler
     * @throws \RuntimeException
     */
    private function request(string $url, string $skeletonXPath): Crawler
    {
        $this->rateLimiter->throttle();

        // Clear the cookie jar before every request. boatrace.jp throttles
        // more aggressively when it sees a returning session cookie, so a
        // stateless request per call is deliberate, not an oversight.
        $this->httpBrowser->getCookieJar()->clear();
        $this->httpBrowser->request('GET', $url);

        $crawler = $this->createCrawler($this->httpBrowser->getInternalResponse()->getContent(), $url);

        if (!$crawler->filterXPath($skeletonXPath)->count()) {
            throw new RuntimeException(
                self::class . "::fetch() - Unexpected page structure for `{$url}`; " .
                'boatrace.jp may be under maintenance or returned an error page.'
            );
        }

        return $crawler;
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string|null
     */
    private function read(PageKey $key): ?string
    {
        try {
            return $this->archive->get($key);
        } catch (PageArchiveException $exception) {
            $this->logger->warning(
                sprintf('Could not read the archived page (%s); fetching it again: %s', $key->describe(), $exception->getMessage()),
                $key->toContext() + ['exception' => $exception],
            );

            return null;
        }
    }

    /**
     * A failed refresh leaves any earlier copy in the archive, and that copy
     * is what later calls read, so the warning must not promise a refetch.
     *
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param string $html
     * @param bool $forceRefresh
     * @return void
     */
    private function write(PageKey $key, string $html, bool $forceRefresh): void
    {
        try {
            $this->archive->put($key, $html);
        } catch (PageArchiveException $exception) {
            $format = $forceRefresh
                ? 'Could not archive the refetched page (%s); any copy archived before is kept and still served, so refetch it with forceRefresh once the archive is fixed: %s'
                : 'Could not archive the fetched page (%s); next time an earlier copy is served if one can be read, otherwise the page is fetched again: %s';

            $this->logger->warning(
                sprintf($format, $key->describe(), $exception->getMessage()),
                $key->toContext() + ['exception' => $exception],
            );
        }
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param int $statusCode
     * @param bool $forceRefresh
     * @return void
     */
    private function warnNotArchived(PageKey $key, int $statusCode, bool $forceRefresh): void
    {
        $format = $forceRefresh
            ? 'Did not archive the refetched page (%s) because the response was HTTP %d; any copy archived before is kept and still served, so refetch it with forceRefresh later.'
            : 'Did not archive the fetched page (%s) because the response was HTTP %d; next time an earlier copy is served if one can be read, otherwise the page is fetched again.';

        $this->logger->warning(
            sprintf($format, $key->describe(), $statusCode),
            $key->toContext() + ['status_code' => $statusCode],
        );
    }

    /**
     * Builds the document the same way for the network and the archive, as
     * BrowserKit does, except that the Content-Type is fixed so that a
     * response without a charset is still read as UTF-8.
     *
     * @param string $html
     * @param string $url
     * @return \Symfony\Component\DomCrawler\Crawler
     */
    private function createCrawler(string $html, string $url): Crawler
    {
        $crawler = new Crawler(null, $url);
        $crawler->addContent($html, 'text/html; charset=UTF-8');

        return $crawler;
    }
}
