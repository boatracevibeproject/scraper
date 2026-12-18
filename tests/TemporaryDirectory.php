<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests;

/**
 * Removes the directories a test created under the system temp directory.
 *
 * @author shimomo
 */
final class TemporaryDirectory
{
    /**
     * @param string $path
     * @return void
     */
    public static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::remove($path . '/' . (string) $entry);
        }

        rmdir($path);
    }
}
