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
     * The archive Scraper uses when none is given: a folder of the current
     * user's own under the temp directory. On Unix the temp directory is
     * shared by every user, and whoever controls the folder controls the
     * pages the scraper returns, so the folder is named after the user,
     * created for the user alone, and refused when it is a link, belongs to
     * someone else or others can write to it.
     *
     * @param string|null $temporaryDirectory defaults to sys_get_temp_dir()
     * @return self
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    public static function inTemporaryDirectory(?string $temporaryDirectory = null): self
    {
        $temporaryDirectory = rtrim($temporaryDirectory ?? sys_get_temp_dir(), '/\\');

        // Windows gives each user a temp directory of their own.
        if (PHP_OS_FAMILY === 'Windows') {
            return new self($temporaryDirectory . DIRECTORY_SEPARATOR . 'bvp-scraper-archive');
        }

        $userId = self::currentUserId($temporaryDirectory);
        $rootDirectory = sprintf('%s/bvp-scraper-archive-%d', $temporaryDirectory, $userId);

        // A failure here (someone else made it first, say) is caught below.
        if (!is_link($rootDirectory) && !is_dir($rootDirectory)) {
            @mkdir($rootDirectory, 0700);
        }

        clearstatcache(true, $rootDirectory);

        if (is_link($rootDirectory) || !is_dir($rootDirectory)) {
            throw new PageArchiveException(sprintf('The archive root directory is a link or not a directory: %s', $rootDirectory));
        }

        if (@fileowner($rootDirectory) !== $userId) {
            throw new PageArchiveException(sprintf('The archive root directory belongs to another user: %s', $rootDirectory));
        }

        if (((int) @fileperms($rootDirectory) & 0022) !== 0) {
            throw new PageArchiveException(sprintf('Other users can write to the archive root directory: %s', $rootDirectory));
        }

        return new self($rootDirectory);
    }

    /**
     * ext-posix is not always installed, so read the owner of a new file.
     *
     * @param string $temporaryDirectory
     * @return int
     * @throws \BVP\Scraper\Archive\PageArchiveException
     */
    private static function currentUserId(string $temporaryDirectory): int
    {
        $probe = @tempnam($temporaryDirectory, 'bvp-scraper-');
        if ($probe === false) {
            throw new PageArchiveException(sprintf('Cannot create a file in the temporary directory: %s', $temporaryDirectory));
        }

        $userId = @fileowner($probe);
        @unlink($probe);

        if ($userId === false) {
            throw new PageArchiveException(sprintf('Cannot tell who owns a file in the temporary directory: %s', $temporaryDirectory));
        }

        return $userId;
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
        try {
            $temporary = sprintf('%s/.tmp-%s', $directory, bin2hex(random_bytes(8)));
        } catch (\Random\RandomException $exception) {
            throw new PageArchiveException(sprintf('Cannot name a temporary file in: %s', $directory), 0, $exception);
        }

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
