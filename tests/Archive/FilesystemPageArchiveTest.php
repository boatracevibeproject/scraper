<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Archive;

use BVP\Scraper\Archive\FilesystemPageArchive;
use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageArchiveException;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\Tests\TemporaryDirectory;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @author shimomo
 */
final class FilesystemPageArchiveTest extends TestCase
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private string $root;

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private string $workingDirectory;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/bvp-scraper-archive-test-' . uniqid();
        $this->workingDirectory = (string) getcwd();
    }

    #[\Override]
    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        TemporaryDirectory::remove($this->root);
        TemporaryDirectory::remove($this->root . '-file');
        TemporaryDirectory::remove($this->root . '-link');
    }

    public function testPlacesRacePagesUnderDateStadiumAndRaceFolders(): void
    {
        $this->assertSame($this->root . '/2026/12/14/24/01/racelist.html.gz', (new FilesystemPageArchive($this->root))->pathFor($this->key()));
    }

    public function testPlacesTheStadiumIndexUnderTheDateFolder(): void
    {
        $key = PageKey::forStadiumIndex(Carbon::parse('2026-12-14'));
        $this->assertSame($this->root . '/2026/12/14/index.html.gz', (new FilesystemPageArchive($this->root))->pathFor($key));
    }

    public function testIgnoresATrailingSlashOnTheRoot(): void
    {
        $this->assertSame($this->root . '/2026/12/14/24/01/racelist.html.gz', (new FilesystemPageArchive($this->root . '/'))->pathFor($this->key()));
    }

    public function testReturnsNullForAPageNeverStored(): void
    {
        $this->assertNull((new FilesystemPageArchive($this->root))->get($this->key()));
    }

    public function testReturnsTheStoredBytesUnchanged(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/../fixtures/racelist-20170331-24-1.html');
        $archive = new FilesystemPageArchive($this->root);
        $archive->put($this->key(), $html);
        $this->assertSame($html, $archive->get($this->key()));
    }

    public function testStoresPlainGzipThatOtherToolsCanRead(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        $archive->put($this->key(), '<html>出走表</html>');
        $this->assertSame('<html>出走表</html>', gzdecode((string) file_get_contents($archive->pathFor($this->key()))));
    }

    public function testLeavesOnlyThePageFileBehind(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        $archive->put($this->key(), '<html>a</html>');
        $archive->put($this->key(), '<html>b</html>');
        $this->assertSame(['racelist.html.gz'], array_values(array_diff((array) scandir(dirname($archive->pathFor($this->key()))), ['.', '..'])));
        $this->assertSame('<html>b</html>', $archive->get($this->key()));
    }

    public function testStoresPagesUnderARelativeRoot(): void
    {
        mkdir($this->root);
        chdir($this->root);
        $archive = new FilesystemPageArchive('archive');
        $archive->put($this->key(), '<html>相対パス</html>');
        $this->assertSame('<html>相対パス</html>', $archive->get($this->key()));
        $this->assertFileExists($this->root . '/archive/2026/12/14/24/01/racelist.html.gz');
    }

    public function testStoresPagesUnderARootReachedThroughASymbolicLink(): void
    {
        mkdir($this->root);
        symlink($this->root, $this->root . '-link');
        $archive = new FilesystemPageArchive($this->root . '-link');
        $archive->put($this->key(), '<html>リンク</html>');
        $this->assertSame('<html>リンク</html>', $archive->get($this->key()));
        $this->assertFileExists($this->root . '/2026/12/14/24/01/racelist.html.gz');
    }

    public function testReplacesALinkAtThePagePathWithoutWritingThroughIt(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        mkdir(dirname($archive->pathFor($this->key())), 0777, true);
        file_put_contents($this->root . '-file', 'outside');
        symlink($this->root . '-file', $archive->pathFor($this->key()));
        $archive->put($this->key(), '<html></html>');
        $this->assertSame('outside', file_get_contents($this->root . '-file'));
        $this->assertFalse(is_link($archive->pathFor($this->key())));
    }

    public function testGivesTheArchivedPageTheModeAPlainWriteWouldGet(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        $archive->put($this->key(), '<html></html>');
        clearstatcache();
        $this->assertSame(0666 & ~umask(), (int) fileperms($archive->pathFor($this->key())) & 0777);
    }

    public function testKeepsTheTemporaryDirectoryArchiveInAFolderOfTheUsersOwn(): void
    {
        mkdir($this->root);
        $folder = $this->root . '/bvp-scraper-archive-' . (int) fileowner($this->root);
        $this->assertSame($folder . '/2026/12/14/24/01/racelist.html.gz', FilesystemPageArchive::inTemporaryDirectory($this->root)->pathFor($this->key()));
        clearstatcache();
        $this->assertSame(0700, (int) fileperms($folder) & 0777);
        $this->assertSame([basename($folder)], array_values(array_diff((array) scandir($this->root), ['.', '..'])));
        FilesystemPageArchive::inTemporaryDirectory($this->root);
    }

    public function testRefusesATemporaryDirectoryArchiveOthersCanWriteTo(): void
    {
        mkdir($this->root);
        $folder = $this->root . '/bvp-scraper-archive-' . (int) fileowner($this->root);
        mkdir($folder);
        chmod($folder, 0777);
        try {
            FilesystemPageArchive::inTemporaryDirectory($this->root);
            $this->fail('Expected PageArchiveException.');
        } catch (PageArchiveException $exception) {
            $this->assertStringContainsString('Other users can write', $exception->getMessage());
        }
    }

    public function testRefusesALinkInPlaceOfTheTemporaryDirectoryArchive(): void
    {
        mkdir($this->root);
        mkdir($this->root . '-link', 0700);
        symlink($this->root . '-link', $this->root . '/bvp-scraper-archive-' . (int) fileowner($this->root));
        try {
            FilesystemPageArchive::inTemporaryDirectory($this->root);
            $this->fail('Expected PageArchiveException.');
        } catch (PageArchiveException $exception) {
            $this->assertStringContainsString('link', $exception->getMessage());
        }
    }

    public function testCreatesTheRootWhenMissing(): void
    {
        new FilesystemPageArchive($this->root);
        $this->assertDirectoryExists($this->root);
    }

    public function testRejectsARootThatCannotBeCreated(): void
    {
        touch($this->root . '-file');
        $this->expectException(PageArchiveException::class);
        new FilesystemPageArchive($this->root . '-file/archive');
    }

    public function testThrowsWhenAPageCannotBeWritten(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        touch($this->root . '/2026');
        $this->expectException(PageArchiveException::class);
        $archive->put($this->key(), '<html></html>');
    }

    public function testRemovesTheTemporaryFileWhenThePageCannotBeMovedIntoPlace(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        mkdir($archive->pathFor($this->key()), 0777, true);

        try {
            $archive->put($this->key(), '<html></html>');
            $this->fail('Expected PageArchiveException.');
        } catch (PageArchiveException) {
            $this->assertSame(['racelist.html.gz'], array_values(array_diff((array) scandir(dirname($archive->pathFor($this->key()))), ['.', '..'])));
        }
    }

    public function testThrowsWhenAStoredPageIsNotGzip(): void
    {
        $archive = new FilesystemPageArchive($this->root);
        mkdir(dirname($archive->pathFor($this->key())), 0777, true);
        file_put_contents($archive->pathFor($this->key()), 'not gzip');
        $this->expectException(PageArchiveException::class);
        $archive->get($this->key());
    }

    public function testArchiveFailuresAreNotRetriedAsFetchFailures(): void
    {
        $this->assertNotInstanceOf(RuntimeException::class, new PageArchiveException('x'));
    }

    /**
     * @return \BVP\Scraper\Archive\PageKey
     */
    private function key(): PageKey
    {
        return PageKey::forRace(Carbon::parse('2026-12-14'), Page::Racelist, 24, 1);
    }
}
