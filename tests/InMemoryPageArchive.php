<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\Archive\PageArchiveInterface;
use BVP\Scraper\Archive\PageKey;

/**
 * Holds the archived pages in an array, keyed by the page's description.
 *
 * @author shimomo
 */
final class InMemoryPageArchive implements PageArchiveInterface
{
    /**
     * @var array<string, string>
     */
    private array $pages = [];

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string|null
     */
    #[\Override]
    public function get(PageKey $key): ?string
    {
        return $this->pages[$key->describe()] ?? null;
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param string $html
     * @return void
     */
    #[\Override]
    public function put(PageKey $key, string $html): void
    {
        $this->pages[$key->describe()] = $html;
    }
}
