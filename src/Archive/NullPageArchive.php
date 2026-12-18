<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

/**
 * Stores nothing and finds nothing.
 *
 * @author shimomo
 */
final class NullPageArchive implements PageArchiveInterface
{
    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string|null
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
        //
    }
}
