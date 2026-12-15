<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

/**
 * @author shimomo
 */
interface ArchivePolicyInterface
{
    /**
     * Decides whether the page is settled enough to be archived.
     *
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return bool
     */
    public function isArchivable(PageKey $key): bool;
}
