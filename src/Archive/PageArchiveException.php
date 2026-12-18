<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

use Exception;

/**
 * Deliberately not a RuntimeException: RetryPolicy retries RuntimeException as
 * a fetch failure, and a broken archive must not be retried that way.
 *
 * @author shimomo
 */
final class PageArchiveException extends Exception
{
    //
}
