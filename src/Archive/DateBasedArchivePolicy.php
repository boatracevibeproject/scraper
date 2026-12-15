<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

use Carbon\CarbonImmutable as Carbon;

/**
 * Pages dated strictly before "today" (in $timezone) are final and archivable;
 * today and future pages can still change, so they are never archived.
 *
 * @author shimomo
 */
final class DateBasedArchivePolicy implements ArchivePolicyInterface
{
    /**
     * @param non-empty-string $timezone
     */
    public function __construct(private readonly string $timezone = 'Asia/Tokyo')
    {
        //
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return bool
     */
    #[\Override]
    public function isArchivable(PageKey $key): bool
    {
        return $key->date->format('Y-m-d') < Carbon::now($this->timezone)->format('Y-m-d');
    }
}
