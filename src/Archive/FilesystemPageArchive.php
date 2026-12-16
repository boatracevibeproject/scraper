<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

/**
 * Stores each page as gzip at
 * `{root}/YYYY/MM/DD/index.html.gz` or
 * `{root}/YYYY/MM/DD/{jcd:02}/{rno:02}/{page}.html.gz`.
 *
 * @author shimomo
 */
final class FilesystemPageArchive implements PageArchiveInterface
{
    private readonly string $rootDirectory;

    /**
     * @param string $rootDirectory
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    public function __construct(string $rootDirectory)
    {
        $this->rootDirectory = rtrim($rootDirectory, '/\\');

        if ($this->rootDirectory === '') {
            throw new PageArchiveException('The archive root directory must not be empty.');
        }

        if (!is_dir($this->rootDirectory) && !@mkdir($this->rootDirectory, 0777, true) && !is_dir($this->rootDirectory)) {
            throw new PageArchiveException(sprintf('Cannot create the archive root directory: %s', $this->rootDirectory));
        }

        if (!is_writable($this->rootDirectory)) {
            throw new PageArchiveException(sprintf('The archive root directory is not writable: %s', $this->rootDirectory));
        }
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string
     */
    public function pathFor(PageKey $key): string
    {
        $directory = $this->rootDirectory . '/' . $key->date->format('Y/m/d');

        if ($key->stadiumNumber === null || $key->raceNumber === null) {
            return sprintf('%s/%s.html.gz', $directory, $key->page->value);
        }

        return sprintf('%s/%02d/%02d/%s.html.gz', $directory, $key->stadiumNumber, $key->raceNumber, $key->page->value);
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @return string|null
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    #[\Override]
    public function get(PageKey $key): ?string
    {
        $path = $this->pathFor($key);

        if (!is_file($path)) {
            return null;
        }

        $compressed = @file_get_contents($path);
        if ($compressed === false) {
            throw new PageArchiveException(sprintf('Cannot read the archived page: %s', $path));
        }

        $html = @gzdecode($compressed);
        if ($html === false) {
            throw new PageArchiveException(sprintf('The archived page is not valid gzip: %s', $path));
        }

        return $html;
    }

    /**
     * @param \BVP\Scraper\Archive\PageKey $key
     * @param string $html
     * @return void
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    #[\Override]
    public function put(PageKey $key, string $html): void
    {
        $path = $this->pathFor($key);
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new PageArchiveException(sprintf('Cannot create the archive directory: %s', $directory));
        }

        $compressed = gzencode($html);
        if ($compressed === false) {
            throw new PageArchiveException(sprintf('Cannot compress the page: %s', $path));
        }

        $temporary = @tempnam($directory, '.tmp-');
        if ($temporary === false) {
            throw new PageArchiveException(sprintf('Cannot create a temporary file in: %s', $directory));
        }

        // tempnam() falls back to the system temp directory when it cannot
        // create the file in $directory, and a rename() from there would not
        // be atomic. It returns a resolved absolute path, so compare resolved
        // paths: a relative root or one reached through a link must still match.
        $resolvedDirectory = realpath($directory);
        if ($resolvedDirectory === false || realpath(dirname($temporary)) !== $resolvedDirectory) {
            @unlink($temporary);
            throw new PageArchiveException(sprintf('Cannot create a temporary file in: %s', $directory));
        }

        // tempnam() creates the file as 0600; give it the mode a plain write would get.
        @chmod($temporary, 0666 & ~umask());

        if (@file_put_contents($temporary, $compressed) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new PageArchiveException(sprintf('Cannot write the archived page: %s', $path));
        }
    }
}
