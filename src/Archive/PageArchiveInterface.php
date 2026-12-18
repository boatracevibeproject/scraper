<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

/**
 * Failures are reported by throwing {@see PageArchiveException}.
 *
 * @author shimomo
 */
interface PageArchiveInterface
{
    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string|null The stored response body, or null when never stored.
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    public function get(PageKey $key): ?string;

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param string $html
     * @return void
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    public function put(PageKey $key, string $html): void;
}
