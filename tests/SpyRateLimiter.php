<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

use BVP\Scraper\RateLimiting\RateLimiterInterface;

/**
 * Counts how many times a request was throttled, without waiting.
 *
 * @author shimomo
 */
final class SpyRateLimiter implements RateLimiterInterface
{
    /**
     * @var int
     */
    public int $calls = 0;

    /**
     * @return void
     */
    #[\Override]
    public function throttle(): void
    {
        $this->calls++;
    }
}
