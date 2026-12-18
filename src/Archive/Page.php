<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

/**
 * The boatrace.jp pages that get archived. The backing value is both the URL
 * path segment and the file name stem.
 *
 * @author shimomo
 */
enum Page: string
{
    case Index = 'index';
    case Racelist = 'racelist';
    case Beforeinfo = 'beforeinfo';
    case Raceresult = 'raceresult';
    case Odds3t = 'odds3t';
    case Odds3f = 'odds3f';
    case Odds2tf = 'odds2tf';
    case Oddsk = 'oddsk';
    case Oddstf = 'oddstf';
}
