<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Archive;

use BVP\Scraper\Archive\NullPageArchive;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class NullPageArchiveTest extends TestCase
{
    public function testForgetsEverythingItIsGiven(): void
    {
        $archive = new NullPageArchive();
        $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Racelist, 24, 1);
        $archive->put($key, '<html></html>');
        $this->assertNull($archive->get($key));
    }
}
