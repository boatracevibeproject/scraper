<?php

declare(strict_types=1);

namespace BVP\Scraper\Contracts;

use Carbon\CarbonInterface;

/**
 * @author shimomo
 */
interface StadiumScraper
{
    /**
     * @param \Carbon\CarbonInterface $date
     * @param bool $forceRefresh
     * @return array<int<1, 24>, non-empty-string>
     */
    public function scrape(CarbonInterface $date, bool $forceRefresh = false): array;
}
