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

        // Create the temporary file exclusively ('x' refuses an existing name,
        // a link included) next to the page, so that the rename() is atomic,
        // and write through the handle, so that a link swapped in for it
        // afterwards cannot redirect the write to a file outside the archive.
        $temporary = sprintf('%s/.tmp-%s', $directory, bin2hex(random_bytes(8)));

        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new PageArchiveException(sprintf('Cannot create a temporary file in: %s', $directory));
        }

        $written = @fwrite($handle, $compressed);
        $closed = @fclose($handle);

        if ($written !== strlen($compressed) || !$closed || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new PageArchiveException(sprintf('Cannot write the archived page: %s', $path));
        }
    }
}
