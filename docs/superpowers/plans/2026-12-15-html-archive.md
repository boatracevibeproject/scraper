# 取得した HTML の保存（13.0）実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 過去日のページの HTML を日付・競艇場・レースごとのフォルダに保存し、毎回そこから解析し直す形にして、返す形を変えても取り直しが起きないようにする。

**Architecture:** 新しい `src/Archive/` に保存の部品（`PageKey`・保存先・保存の規則）と、ページ 1 枚を「保存済みなら読む／無ければ待って取りに行き保存する」`PageFetcher` を置く。各スクレイパは `HttpBrowser` の代わりに `PageFetcher` を受け取り、ページの入口を 1 か所にまとめる。`Scraper` の解析後キャッシュ（`src/Caching/`）は削除する。

**Tech Stack:** PHP ^8.3、symfony/browser-kit・dom-crawler・http-client、psr/log、PHPUnit 12/13、Psalm（errorLevel 1）、Pint

**Spec:** `docs/superpowers/specs/2026-12-15-html-archive-design.md`

## Global Constraints

- 返す形（`scrape*()` の返り値のキーと値）は 12.2 から変えない。`tests/Scrapers/*DataProvider.php` の期待値は 1 文字も変えない
- 保存の置き方: `{root}/{YYYY}/{MM}/{DD}/index.html.gz`（開催場一覧）と `{root}/{YYYY}/{MM}/{DD}/{jcd:02}/{rno:02}/{page}.html.gz`
- ページ名は boatrace.jp の URL のパス名: `index` / `racelist` / `beforeinfo` / `raceresult` / `odds3t` / `odds3f` / `odds2tf` / `oddsk` / `oddstf`
- 中身はレスポンス本文のバイト列そのままを gzip したもの
- 保存するのは Asia/Tokyo で今日より前の日付だけ
- 既定の保存先: `sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bvp-scraper-archive'`
- `PageArchiveException` は `RuntimeException` を継承しない（`RetryPolicy` が `RuntimeException` を再試行するため）
- 呼び出し間隔の制御（`throttle()`）は、実際にサイトへ取りに行くとき 1 回だけ。`ThrottleRateLimiter` の 1 秒の下限は触らない
- static な状態・プロセス全体で共有する状態を持たない
- 依存: `psr/log` `^2.0 || ^3.0` を加え、`psr/simple-cache` と `symfony/cache` を外す
- 既存の書き方に合わせる: すべてのメソッドに `@param` / `@return` の docblock、契約の実装には `#[\Override]`、`declare(strict_types=1);`
- 各タスクの終わりに `vendor/bin/phpunit`・`vendor/bin/psalm --no-progress`・`composer lint` がすべて通ること。Psalm は `tests/` も errorLevel 1 で見るので、テスト側の配列や無名クラスにも既存のテストと同じく型の注釈を付ける
- コミットメッセージは既存の履歴に合わせて日本語の Conventional Commits。末尾に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`

## Review Focus

- 複数のプロセスが同じページを同時に書く（api は日付の範囲を分けて並行に走らせ、範囲が重なることもある）→ 書きかけのファイルも一時ファイルも残らず、最後に書いた中身が読める。Task 1 の `testLeavesOnlyThePageFileBehind`
- サーバが `Content-Type` に charset を付けずに返す → 日本語が化けず、保存済みから読んでも同じ文字列になる。Task 2 の `testReadsJapaneseTextWhenTheServerOmitsTheCharset`
- 保存先のルートを末尾の `/` 付きで渡す → 置き方は同じになる。Task 1 の `testIgnoresATrailingSlashOnTheRoot`
- 12.x の設定のまま `cache:` を名前付き引数で渡して上げる → 黙って動かず、その場でエラーになる。Task 4 の `testRejectsTheRemovedCacheArgument`
- 200 で本文が空のレスポンス → 例外になり、何も保存されない。Task 2 の `testThrowsAndArchivesNothingForAnEmptyBody`

---

### Task 1: 保存の部品（PageKey・保存先・保存の規則）

**Files:**
- Create: `src/Archive/Page.php`
- Create: `src/Archive/PageKey.php`
- Create: `src/Archive/PageArchiveException.php`
- Create: `src/Archive/PageArchiveInterface.php`
- Create: `src/Archive/NullPageArchive.php`
- Create: `src/Archive/FilesystemPageArchive.php`
- Create: `src/Archive/ArchivePolicyInterface.php`
- Create: `src/Archive/DateBasedArchivePolicy.php`
- Test: `tests/Archive/PageKeyTest.php`
- Test: `tests/Archive/FilesystemPageArchiveTest.php`
- Test: `tests/Archive/NullPageArchiveTest.php`
- Test: `tests/Archive/DateBasedArchivePolicyTest.php`

**Interfaces:**
- Consumes: なし
- Produces:
  - `enum Page: string` — `Index = 'index'`, `Racelist = 'racelist'`, `Beforeinfo = 'beforeinfo'`, `Raceresult = 'raceresult'`, `Odds3t = 'odds3t'`, `Odds3f = 'odds3f'`, `Odds2tf = 'odds2tf'`, `Oddsk = 'oddsk'`, `Oddstf = 'oddstf'`
  - `final readonly class PageKey`（コンストラクタは private）
    - `public CarbonInterface $date; public Page $page; public ?int $stadiumNumber; public ?int $raceNumber;`（Psalm 型は `int<1, 24>|null` / `int<1, 12>|null`）
    - `public static function forStadiumIndex(CarbonInterface $date): self`
    - `public static function forRace(CarbonInterface $date, Page $page, int $stadiumNumber, int $raceNumber): self` — `Page::Index` なら `InvalidArgumentException`
    - `public function url(string $baseUrl): string`
    - `public function describe(): string`
    - `public function toContext(): array{date: non-empty-string, page: non-empty-string, stadium_number: ?int, race_number: ?int}`
  - `final class PageArchiveException extends \Exception`
  - `interface PageArchiveInterface` — `get(PageKey $key): ?string`、`put(PageKey $key, string $html): void`。docblock に「失敗は `PageArchiveException` で知らせる」と書く
  - `final class NullPageArchive implements PageArchiveInterface`
  - `final class FilesystemPageArchive implements PageArchiveInterface` — `__construct(string $rootDirectory)`（`@throws PageArchiveException`）、`pathFor(PageKey $key): string`
  - `interface ArchivePolicyInterface` — `isArchivable(PageKey $key): bool`
  - `final class DateBasedArchivePolicy implements ArchivePolicyInterface` — `__construct(string $timezone = 'Asia/Tokyo')`

- [ ] **Step 1: 失敗するテストを書く**

`tests/Archive/PageKeyTest.php`:

```php
public function testBuildsTheRaceUrlFromThePageName(): void
{
    $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1);
    $this->assertSame('https://www.boatrace.jp/owpc/pc/race/raceresult?hd=20170331&jcd=24&rno=1', $key->url('https://www.boatrace.jp'));
}

public function testPadsTheStadiumNumberInTheUrl(): void
{
    $key = PageKey::forRace(Carbon::parse('2019-10-14'), Page::Odds3t, 2, 1);
    $this->assertSame('https://www.boatrace.jp/owpc/pc/race/odds3t?hd=20191014&jcd=02&rno=1', $key->url('https://www.boatrace.jp'));
}

public function testBuildsTheStadiumIndexUrl(): void
{
    $key = PageKey::forStadiumIndex(Carbon::parse('2017-03-31'));
    $this->assertSame('https://www.boatrace.jp/owpc/pc/race/index?hd=20170331', $key->url('https://www.boatrace.jp'));
}

public function testRejectsTheIndexPageForARace(): void
{
    $this->expectException(InvalidArgumentException::class);
    PageKey::forRace(Carbon::parse('2017-03-31'), Page::Index, 24, 1);
}

public function testDescribesItselfForLogs(): void
{
    $this->assertSame('2017-03-31 stadium 24 race 1 raceresult', PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1)->describe());
    $this->assertSame('2017-03-31 index', PageKey::forStadiumIndex(Carbon::parse('2017-03-31'))->describe());
}

public function testExposesItsValuesAsLogContext(): void
{
    $this->assertSame(
        ['date' => '2017-03-31', 'page' => 'raceresult', 'stadium_number' => 24, 'race_number' => 1],
        PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1)->toContext(),
    );
    $this->assertSame(
        ['date' => '2017-03-31', 'page' => 'index', 'stadium_number' => null, 'race_number' => null],
        PageKey::forStadiumIndex(Carbon::parse('2017-03-31'))->toContext(),
    );
}
```

`tests/Archive/FilesystemPageArchiveTest.php`（`setUp()` で `$this->root = sys_get_temp_dir() . '/bvp-scraper-archive-test-' . uniqid();`、`key()` は `PageKey::forRace(Carbon::parse('2026-12-14'), Page::Racelist, 24, 1)`）:

```php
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
```

`tests/Archive/NullPageArchiveTest.php`:

```php
public function testForgetsEverythingItIsGiven(): void
{
    $archive = new NullPageArchive();
    $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Racelist, 24, 1);
    $archive->put($key, '<html></html>');
    $this->assertNull($archive->get($key));
}
```

`tests/Archive/DateBasedArchivePolicyTest.php`（`tests/Caching/DateBasedCachePolicyTest.php` の 3 件を移す。Task 4 で元のほうは消す）:

```php
public function testPastDateIsArchivable(): void
{
    $this->assertTrue($this->policy->isArchivable(PageKey::forRace(Carbon::now('Asia/Tokyo')->subDay(), Page::Raceresult, 24, 1)));
}

public function testTodayIsNotArchivable(): void
{
    $this->assertFalse($this->policy->isArchivable(PageKey::forStadiumIndex(Carbon::now('Asia/Tokyo'))));
}

public function testFutureDateIsNotArchivable(): void
{
    $this->assertFalse($this->policy->isArchivable(PageKey::forRace(Carbon::now('Asia/Tokyo')->addDay(), Page::Racelist, 24, 1)));
}
```

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Archive`
Expected: FAIL（`Class "BVP\Scraper\Archive\PageKey" not found` など）

- [ ] **Step 3: `src/Archive/` の 8 ファイルを実装する**

- `PageKey::url()` の形: 一覧は `sprintf('%s/owpc/pc/race/index?hd=%s', $baseUrl, $date->format('Ymd'))`、レースは `sprintf('%s/owpc/pc/race/%s?hd=%s&jcd=%02d&rno=%d', $baseUrl, $page->value, $date->format('Ymd'), $stadiumNumber, $raceNumber)`（今の各スクレイパの URL と同じ）
- `FilesystemPageArchive::__construct()`: 末尾の区切り文字を落としてから、ディレクトリが無ければ再帰的に作る。作れない、または `is_writable()` でなければ `PageArchiveException`
- `put()`: 置き場所のディレクトリを（無ければ）作り、**同じディレクトリ**の一時ファイルに `gzencode($html)` を書いてから `rename()` する。どこかで失敗したら一時ファイルを消して `PageArchiveException`。PHP の警告は `@` で抑え、戻り値で判定する
- `get()`: ファイルが無ければ null。読めない、または `gzdecode()` が false なら `PageArchiveException`
- `DateBasedArchivePolicy::isArchivable()`: `$key->date->format('Y-m-d') < CarbonImmutable::now($this->timezone)->format('Y-m-d')`（今の `DateBasedCachePolicy` と同じ規則）

- [ ] **Step 4: テストが通ることを確かめる**

Run: `vendor/bin/phpunit tests/Archive && vendor/bin/psalm --no-progress && composer lint`
Expected: すべて PASS、Psalm は `No errors found!`

- [ ] **Step 5: コミット**

```bash
git add src/Archive tests/Archive
git commit -m "feat: 取得したページを日付・競艇場・レースのフォルダに gzip で保存する部品を足す"
```

---

### Task 2: PageFetcher（保存済みを読む／無ければ待って取りに行き保存する）

**Files:**
- Modify: `composer.json`・`composer.lock`（`psr/log` を加える）
- Create: `src/Archive/PageFetcher.php`
- Create: `tests/SpyRateLimiter.php`
- Create: `tests/SpyLogger.php`
- Create: `tests/InMemoryPageArchive.php`
- Test: `tests/Archive/PageFetcherTest.php`

**Interfaces:**
- Consumes: Task 1 の `PageKey`・`Page`・`PageArchiveInterface`・`PageArchiveException`・`ArchivePolicyInterface`・`DateBasedArchivePolicy`、既存の `RateLimiterInterface`
- Produces:
  - `final class PageFetcher`
    - `__construct(HttpBrowser $httpBrowser, RateLimiterInterface $rateLimiter, PageArchiveInterface $archive, ArchivePolicyInterface $archivePolicy, LoggerInterface $logger)`
    - `fetch(PageKey $key, string $url, string $skeletonXPath, bool $forceRefresh = false): Crawler` — 骨組みが無ければ `RuntimeException`
  - テスト用: `BVP\Scraper\Tests\SpyRateLimiter`（`public int $calls`）、`BVP\Scraper\Tests\SpyLogger`（`AbstractLogger` を継承、`public array $records` に `['level' => $level, 'message' => (string) $message, 'context' => $context]` を積む）、`BVP\Scraper\Tests\InMemoryPageArchive`（`describe()` をキーに配列で持つ）

- [ ] **Step 1: `psr/log` を加える**

Run: `composer require "psr/log:^2.0 || ^3.0"`
Expected: `composer.json` の `require` に `"psr/log": "^2.0 || ^3.0"` が入る

- [ ] **Step 2: テスト用の 3 クラスと、失敗するテストを書く**

`tests/Archive/PageFetcherTest.php` の定数と組み立て:

- `SKELETON = 'descendant-or-self::body/main/div/div/div'`
- `PAGE = '<html><body><main><div><div><div>出走表</div></div></div></main></body></html>'`
- `BROKEN = '<html><body>ただいまメンテナンス中です</body></html>'`
- `URL = 'https://www.boatrace.jp/owpc/pc/race/racelist?hd=20170331&jcd=24&rno=1'`
- `pastKey()` = `PageKey::forRace(Carbon::parse('2017-03-31'), Page::Racelist, 24, 1)`
- `fetcher(string $body, PageArchiveInterface $archive, array $headers = ['content-type' => 'text/html; charset=UTF-8']): PageFetcher` — 呼ばれるたびに `$this->requests++` して `new MockResponse($body, ['response_headers' => $headers])` を返す `MockHttpClient`、`$this->limiter = new SpyRateLimiter()`、`$this->logger = new SpyLogger()`、`new DateBasedArchivePolicy()`

```php
public function testFetchesAndArchivesAPastPage(): void
{
    $archive = new InMemoryPageArchive();
    $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
    $this->assertSame(1, $this->requests);
    $this->assertSame(1, $this->limiter->calls);
    $this->assertSame(self::PAGE, $archive->get($this->pastKey()));
}

public function testReadsAnArchivedPageWithoutTheNetworkOrTheThrottle(): void
{
    $archive = new InMemoryPageArchive();
    $archive->put($this->pastKey(), self::PAGE);
    $crawler = $this->fetcher(self::BROKEN, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
    $this->assertSame(0, $this->requests);
    $this->assertSame(0, $this->limiter->calls);
}

public function testNeverArchivesTodaysPage(): void
{
    $archive = new InMemoryPageArchive();
    $key = PageKey::forRace(Carbon::now('Asia/Tokyo'), Page::Racelist, 24, 1);
    $fetcher = $this->fetcher(self::PAGE, $archive);
    $fetcher->fetch($key, self::URL, self::SKELETON);
    $fetcher->fetch($key, self::URL, self::SKELETON);
    $this->assertSame(2, $this->requests);
    $this->assertNull($archive->get($key));
}

public function testForceRefreshFetchesAgainAndOverwrites(): void
{
    $archive = new InMemoryPageArchive();
    $archive->put($this->pastKey(), '<html><body><main><div><div><div>古い</div></div></div></main></body></html>');
    $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON, forceRefresh: true);
    $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
    $this->assertSame(1, $this->requests);
    $this->assertSame(self::PAGE, $archive->get($this->pastKey()));
}

public function testThrowsAndArchivesNothingWhenTheSkeletonIsMissing(): void
{
    $archive = new InMemoryPageArchive();
    $this->expectException(RuntimeException::class);
    try {
        $this->fetcher(self::BROKEN, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    } finally {
        $this->assertNull($archive->get($this->pastKey()));
    }
}

public function testThrowsAndArchivesNothingForAnEmptyBody(): void
{
    $archive = new InMemoryPageArchive();
    $this->expectException(RuntimeException::class);
    try {
        $this->fetcher('', $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    } finally {
        $this->assertNull($archive->get($this->pastKey()));
    }
}

public function testReadsJapaneseTextWhenTheServerOmitsTheCharset(): void
{
    $archive = new InMemoryPageArchive();
    $fetcher = $this->fetcher(self::PAGE, $archive, ['content-type' => 'text/html']);
    $this->assertSame('出走表', $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->filterXPath(self::SKELETON)->text());
    $this->assertSame('出走表', $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->filterXPath(self::SKELETON)->text());
}

public function testBuildsTheSameDocumentFromTheArchiveAsFromTheNetwork(): void
{
    $html = (string) file_get_contents(__DIR__ . '/../fixtures/racelist-20170331-24-1.html');
    $fetcher = $this->fetcher($html, new InMemoryPageArchive());
    $live = $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->html();
    $archived = $fetcher->fetch($this->pastKey(), self::URL, self::SKELETON)->html();
    $this->assertSame($live, $archived);
    $this->assertSame(1, $this->requests);
}

public function testReturnsThePageAndWarnsWhenTheArchiveCannotWrite(): void
{
    $archive = new class implements PageArchiveInterface {
        public function get(PageKey $key): ?string { return null; }
        public function put(PageKey $key, string $html): void { throw new PageArchiveException('disk full'); }
    };
    $crawler = $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    $this->assertSame('出走表', $crawler->filterXPath(self::SKELETON)->text());
    $this->assertCount(1, $this->logger->records);
    $record = $this->logger->records[0];
    $this->assertSame(LogLevel::WARNING, $record['level']);
    $this->assertStringContainsString('2017-03-31 stadium 24 race 1 racelist', $record['message']);
    $this->assertStringContainsString('disk full', $record['message']);
    $this->assertInstanceOf(PageArchiveException::class, $record['context']['exception']);
    unset($record['context']['exception']);
    $this->assertSame(['date' => '2017-03-31', 'page' => 'racelist', 'stadium_number' => 24, 'race_number' => 1], $record['context']);
}

public function testFetchesAgainAndWarnsWhenTheArchiveCannotRead(): void
{
    $archive = new class implements PageArchiveInterface {
        public ?string $stored = null;
        public function get(PageKey $key): ?string { throw new PageArchiveException('corrupt'); }
        public function put(PageKey $key, string $html): void { $this->stored = $html; }
    };
    $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    $this->assertSame(1, $this->requests);
    $this->assertCount(1, $this->logger->records);
    $this->assertStringContainsString('corrupt', $this->logger->records[0]['message']);
    $this->assertSame(self::PAGE, $archive->stored);
}

public function testLetsOtherArchiveFailuresThrough(): void
{
    $archive = new class implements PageArchiveInterface {
        public function get(PageKey $key): ?string { throw new LogicException('bug'); }
        public function put(PageKey $key, string $html): void {}
    };
    $this->expectException(LogicException::class);
    try {
        $this->fetcher(self::PAGE, $archive)->fetch($this->pastKey(), self::URL, self::SKELETON);
    } finally {
        $this->assertSame(0, $this->requests);
    }
}

public function testClearsCookiesBeforeEachRequest(): void
{
    // MockHttpClient のコールバックで $options['headers'] に 'cookie:' で始まる行があるかを記録し、
    // 1 回目のレスポンスに 'set-cookie' => 'session=abc; path=/' を付ける。今日の日付のキーで 2 回 fetch する。
    $this->assertSame([false, false], $sentCookie);
}
```

- [ ] **Step 3: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Archive/PageFetcherTest.php`
Expected: FAIL（`Class "BVP\Scraper\Archive\PageFetcher" not found`）

- [ ] **Step 4: `src/Archive/PageFetcher.php` を実装する**

`fetch()` の流れ（spec「3. 取得の流れ」のとおり）:

1. `$archivable = $this->archivePolicy->isArchivable($key)`
2. `$archivable && !$forceRefresh` なら保存先から読む。`PageArchiveException` は警告を残して null 扱い。読めたら Crawler を作って返す（`throttle()` しない）
3. `throttle()` → クッキーを消す（`$this->httpBrowser->getCookieJar()->clear()`。今の `BaseScraper::requestAndClearCookies()` の docblock の理由もここへ移す）→ `request('GET', $url)` → `getInternalResponse()->getContent()` で本文を取る
4. 本文から Crawler を作り、`$skeletonXPath` が 0 件なら `RuntimeException`。文言は今の `requestAndAssertPage()` と同じ（`"…Unexpected page structure for `{$url}`; boatrace.jp may be under maintenance or returned an error page."`）
5. `$archivable` なら保存する。`PageArchiveException` は警告を残して続ける
6. Crawler を返す

Crawler はどちらの経路でも 1 つの private メソッドで作る: `new Crawler(null, $url)` に `addContent($html, 'text/html; charset=UTF-8')`（BrowserKit の `createCrawlerFromContent()` と同じ作り方で、Content-Type だけ固定）。

警告の文言（固定）と context:

- 読めなかったとき: `sprintf('Could not read the archived page (%s); fetching it again: %s', $key->describe(), $exception->getMessage())`
- 保存できなかったとき: `sprintf('Could not archive the fetched page (%s); it will be fetched again next time: %s', $key->describe(), $exception->getMessage())`
- context はどちらも `$key->toContext() + ['exception' => $exception]`

捕まえるのは `PageArchiveException` だけ。

- [ ] **Step 5: テストが通ることを確かめる**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress && composer lint`
Expected: すべて PASS

- [ ] **Step 6: コミット**

```bash
git add composer.json composer.lock src/Archive/PageFetcher.php tests/SpyRateLimiter.php tests/SpyLogger.php tests/InMemoryPageArchive.php tests/Archive/PageFetcherTest.php
git commit -m "feat: 保存済みのページを読み、無ければ待って取りに行き保存する PageFetcher を足す"
```

---

### Task 3: スクレイパのページの入口を PageFetcher にする（振る舞いは変えない）

この時点では `Scraper` は今の解析後キャッシュを使い続け、`PageFetcher` には `NullPageArchive` を渡す。12.x と同じ振る舞いのまま、待ちの入れ場所だけがページの入口へ移る。

**Files:**
- Modify: `src/Scrapers/BaseScraper.php`（`requestAndClearCookies()` と `requestAndAssertPage()` を削除）
- Modify: `src/Contracts/Scraper.php`、`src/Contracts/StadiumScraper.php`
- Modify: `src/Scrapers/ProgramScraper.php`、`PreviewScraper.php`、`ResultScraper.php`、`StadiumScraper.php`、`OddsScraper.php`
- Modify: `src/Scraper.php`（コンストラクタで `PageFetcher` を作る。`fetch()` と `scrapeStadium()` の `$this->rateLimiter->throttle()` を削除）
- Modify: `tests/MockBrowser.php`
- Create: `tests/TestPageFetcher.php`
- Modify: `tests/Scrapers/ProgramScraperTest.php`、`PreviewScraperTest.php`、`ResultScraperTest.php`、`StadiumScraperTest.php`、`OddsScraperTest.php`
- Delete: `tests/Scrapers/BaseScraperTest.php`（骨組みの検査は Task 2 の `PageFetcherTest` が受け持つ）

**Interfaces:**
- Consumes: Task 2 の `PageFetcher::__construct()` と `fetch()`、Task 1 の `PageKey`・`Page`・`NullPageArchive`・`DateBasedArchivePolicy`
- Produces:
  - `BaseScraper::__construct(protected readonly PageFetcher $pageFetcher)`
  - `BaseScraper::fetchPage(PageKey $key, bool $forceRefresh = false): Crawler`（protected。`$this->pageFetcher->fetch($key, $key->url($this->baseUrl), $this->baseXPath, $forceRefresh)`）
  - `Contracts\Scraper::scrape(CarbonInterface $date, int $stadiumNumber, int $raceNumber, bool $forceRefresh = false): array`
  - `Contracts\StadiumScraper::scrape(CarbonInterface $date, bool $forceRefresh = false): array`
  - `OddsScraper::__construct(PageFetcher $pageFetcher)`（`RateLimiterInterface` を受け取らない）。公開メソッド 13 個すべての末尾に `bool $forceRefresh = false`
  - `MockBrowser::create(?string $fixture = null, ?int &$requestCount = null): HttpBrowser`（リクエストのたびに `$requestCount` を 1 増やす）
  - `MockBrowser::fixturePath(string $url): string`（public static。URL に対応する `tests/fixtures/` の絶対パス。今の private `resolve()` を使う）
  - `TestPageFetcher::create(?string $fixture = null, ?PageArchiveInterface $archive = null, ?RateLimiterInterface $rateLimiter = null, ?LoggerInterface $logger = null, ?int &$requestCount = null): PageFetcher`（省略時は `NullPageArchive`・`SpyRateLimiter`・`NullLogger`、規則は `DateBasedArchivePolicy`）

- [ ] **Step 1: テストの組み立てを差し替え、失敗するテストを足す**

- 5 つのスクレイパのテストの `setUp()` とテスト内の組み立てを `new XxxScraper(TestPageFetcher::create())`（fixture 指定のあるものは `TestPageFetcher::create('raceresult-missing-amount.html')` のように）に置き換える
- `OddsScraperTest` に足す:

```php
public function testThrottlesOncePerPage(): void
{
    $limiter = new SpyRateLimiter();
    $scraper = new OddsScraper(TestPageFetcher::create(rateLimiter: $limiter, requestCount: $requests));
    $date = Carbon::parse('2017-03-31');

    $scraper->scrape($date, 24, 1);
    $this->assertSame(5, $limiter->calls);
    $this->assertSame(5, $requests);

    $scraper->scrapeTriple($date, 24, 1);
    $scraper->scrapePair($date, 24, 1);
    $scraper->scrapeSingle($date, 24, 1);
    $this->assertSame(10, $limiter->calls);
    $this->assertSame(10, $requests);
}
```

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Scrapers`
Expected: FAIL（`Class "BVP\Scraper\Tests\TestPageFetcher" not found` など）

- [ ] **Step 3: スクレイパを差し替える**

- 各スクレイパの「URL を `sprintf` で組み立てて `requestAndAssertPage('GET', $url)`」を `$this->fetchPage(PageKey::forRace($date, Page::Xxx, $stadiumNumber, $raceNumber), $forceRefresh)` に置き換える（一覧は `PageKey::forStadiumIndex($date)`）。ページ名: 出走表 `Racelist`、直前情報 `Beforeinfo`、結果 `Raceresult`、オッズは `scrapeTrifecta` `Odds3t` / `scrapeTrio` `Odds3f` / `scrapeExactaAndQuinella` `Odds2tf` / `scrapeQuinellaPlace` `Oddsk` / `scrapeWinAndPlace` `Oddstf`
- `OddsScraper` の `$this->rateLimiter->throttle()`（`scrape()` に 4 か所、`scrapeTriple()` と `scrapePair()` に 1 か所ずつ）を消し、まとめて呼ぶメソッドは受け取った `$forceRefresh` を各ページへ渡す
- `Scraper::__construct()` で `$this->pageFetcher = new PageFetcher($this->httpBrowser, $this->rateLimiter, new NullPageArchive(), new DateBasedArchivePolicy(), new NullLogger())` を作って各スクレイパへ渡す。`OddsScraper` には `rateLimiter` を渡さない
- `Scraper::fetch()` と `scrapeStadium()` の `$this->rateLimiter->throttle()` を消す（待ちは `PageFetcher` が入れる）。解析後キャッシュはこのタスクでは残す

- [ ] **Step 4: テストが通ることを確かめる**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress && composer lint`
Expected: すべて PASS（`tests/Scrapers/*DataProvider.php` は変更なし）

- [ ] **Step 5: コミット**

```bash
git add src tests
git commit -m "refactor: スクレイパのページの入口を PageFetcher にまとめ、待ちを取りに行くときだけにする"
```

---

### Task 4: Scraper を保存したページで動かす（13.0 の切り替え）

**Files:**
- Modify: `src/Scraper.php`
- Modify: `composer.json`・`composer.lock`（`symfony/cache` と `psr/simple-cache` を外す）
- Delete: `src/Caching/CacheFactory.php`、`CacheKeyFactory.php`、`CachePolicyInterface.php`、`DateBasedCachePolicy.php`
- Delete: `tests/Caching/CacheKeyFactoryTest.php`、`DateBasedCachePolicyTest.php`
- Create: `tests/ScraperArchiveTest.php`
- Modify: `tests/ForceRefreshTest.php`、`tests/BrokenPageTest.php`、`tests/BatchScraperFailureIsolationTest.php`、`tests/ScraperTest.php`、`tests/BatchScraperTest.php`、`tests/Smoke/LiveSiteSmokeTest.php`

**Interfaces:**
- Consumes: Task 1〜3 のすべて（`MockBrowser::create(…, &$requestCount)`、`MockBrowser::fixturePath()`、`SpyRateLimiter`、`SpyLogger`）
- Produces:

  ```php
  public function __construct(
      ?HttpBrowser $httpBrowser = null,
      RateLimiterInterface $rateLimiter = new ThrottleRateLimiter(),
      ?PageArchiveInterface $archive = null,
      ArchivePolicyInterface $archivePolicy = new DateBasedArchivePolicy(),
      RetryPolicy $retryPolicy = new RetryPolicy(),
      LoggerInterface $logger = new NullLogger(),
  )
  ```

  `$archive` が null なら `new FilesystemPageArchive(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bvp-scraper-archive')`。`scrape*()` の引数と返り値は変えない

- [ ] **Step 1: 失敗するテストを書く**

`tests/ScraperArchiveTest.php`（`setUp()` で `$this->root = sys_get_temp_dir() . '/bvp-scraper-archive-test-' . uniqid();`、`tearDown()` で `Carbon::setTestNow();`。`scraper(?int &$requests, RateLimiterInterface $limiter = new SpyRateLimiter(), int $attempts = 1)` は `MockBrowser::create(null, $requests)`・`new FilesystemPageArchive($this->root)`・`new RetryPolicy(maxAttempts: $attempts, retryDelaySeconds: 0)` で組み立てる）:

```php
public function testSecondCallForAPastRaceReadsTheArchive(): void
{
    $limiter = new SpyRateLimiter();
    $scraper = $this->scraper($requests, $limiter);
    ['arguments' => $arguments, 'expected' => $expected] = ResultScraperDataProvider::scrapeProvider()[0];
    $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
    $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
    $this->assertSame(1, $requests);
    $this->assertSame(1, $limiter->calls);
}

public function testTodaysRaceIsFetchedEveryTimeAndNeverArchived(): void
{
    Carbon::setTestNow(Carbon::parse('2017-03-31 12:00:00', 'Asia/Tokyo'));
    $scraper = $this->scraper($requests);
    $scraper->scrapeResult('2017-03-31', 24, 1);
    $scraper->scrapeResult('2017-03-31', 24, 1);
    $this->assertSame(2, $requests);
    $this->assertFileDoesNotExist($this->root . '/2017/03/31/24/01/raceresult.html.gz');
}

public function testOddsArchiveEveryPageAndShareThemAcrossMethods(): void
{
    $scraper = $this->scraper($requests);
    $scraper->scrapeOdds('2017-03-31', 24, 1);
    $this->assertSame(5, $requests);
    foreach (['odds3t', 'odds3f', 'odds2tf', 'oddsk', 'oddstf'] as $page) {
        $this->assertFileExists($this->root . "/2017/03/31/24/01/{$page}.html.gz");
    }
    $scraper->scrapeWin('2017-03-31', 24, 1);
    $scraper->scrapePlace('2017-03-31', 24, 1);
    $scraper->scrapeTrifecta('2017-03-31', 24, 1);
    $scraper->scrapePair('2017-03-31', 24, 1);
    $this->assertSame(5, $requests);
}

public function testRetryReusesPagesArchivedByTheFailedAttempt(): void
{
    // MockHttpClient のコールバック: 毎回 $requests++。URL に '/odds2tf?' を含む 1 回目だけ
    // '<html><body>ただいまメンテナンス中です</body></html>' を返し、それ以外は MockBrowser::fixturePath($url) の中身を返す。
    // Scraper は archive: new FilesystemPageArchive($this->root)、retryPolicy: new RetryPolicy(maxAttempts: 2, retryDelaySeconds: 0)。
    $this->assertSame(OddsScraperDataProvider::scrapeProvider()[0]['expected'], $scraper->scrapeOdds('2017-03-31', 24, 1));
    $this->assertSame(6, $requests);
}

#[DataProviderExternal(ProgramScraperDataProvider::class, 'scrapeProvider')]
public function testArchivedProgramPagesParseExactlyLikeLivePages(array $arguments, array $expected): void
{
    $this->assertArchivedMatchesLive(fn(Scraper $scraper): array => $scraper->scrapeProgram(...$arguments), $expected);
}
// 同じ形で Preview（PreviewScraperDataProvider::scrapeProvider → scrapePreview）、
// Result（ResultScraperDataProvider::scrapeProvider → scrapeResult）、
// Odds（OddsScraperDataProvider::scrapeProvider → scrapeOdds）、
// Stadium（StadiumScraperDataProvider::scrapeStadiumsProvider → scrapeStadium）の 4 件も書く。

private function assertArchivedMatchesLive(callable $call, array $expected): void
{
    $live = new Scraper(httpBrowser: MockBrowser::create(), rateLimiter: new SpyRateLimiter(), archive: new FilesystemPageArchive($this->root));
    $this->assertSame($expected, $call($live));
    $offline = new Scraper(httpBrowser: MockBrowser::create(null, $offlineRequests), rateLimiter: new SpyRateLimiter(), archive: new FilesystemPageArchive($this->root));
    $this->assertSame($expected, $call($offline));
    $this->assertSame(0, $offlineRequests);
}

public function testWarnsAndStillReturnsWhenTheArchiveCannotWrite(): void
{
    $logger = new SpyLogger();
    $archive = new class implements PageArchiveInterface {
        public function get(PageKey $key): ?string { return null; }
        public function put(PageKey $key, string $html): void { throw new PageArchiveException('disk full'); }
    };
    $scraper = new Scraper(httpBrowser: MockBrowser::create(), rateLimiter: new SpyRateLimiter(), archive: $archive, logger: $logger);
    ['arguments' => $arguments, 'expected' => $expected] = ResultScraperDataProvider::scrapeProvider()[0];
    $this->assertSame($expected, $scraper->scrapeResult(...$arguments));
    $this->assertCount(1, $logger->records);
}

public function testRejectsTheRemovedCacheArgument(): void
{
    // Psalm がこの呼び出しを指摘したら、その 1 行だけ @psalm-suppress で抑える
    $this->expectException(\Error::class);
    $arguments = ['cache' => null];
    new Scraper(...$arguments);
}

public function testDefaultsToAnArchiveUnderTheSystemTempDirectory(): void
{
    new Scraper(httpBrowser: MockBrowser::create());
    $this->assertDirectoryExists(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bvp-scraper-archive');
}
```

`tests/ForceRefreshTest.php` を書き直す:

```php
public function testForceRefreshFetchesAgainAndOverwritesTheArchivedPage(): void
{
    $archive = new FilesystemPageArchive(sys_get_temp_dir() . '/bvp-scraper-force-refresh-test-' . uniqid());
    $key = PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1);
    $archive->put($key, (string) file_get_contents(__DIR__ . '/fixtures/raceresult-20260729-17-11.html'));
    $scraper = new Scraper(httpBrowser: MockBrowser::create(), rateLimiter: new SpyRateLimiter(), archive: $archive);
    ['arguments' => [$date, $stadiumNumber, $raceNumber], 'expected' => $correct] = ResultScraperDataProvider::scrapeProvider()[0];

    $this->assertNotSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber), 'A normal call must trust the archived page.');
    $this->assertSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber, forceRefresh: true));
    $this->assertSame($correct, $scraper->scrapeResult($date, $stadiumNumber, $raceNumber));
    $this->assertSame((string) file_get_contents(__DIR__ . '/fixtures/raceresult-20170331-24-1.html'), $archive->get($key));
}
```

`tests/BrokenPageTest.php` を書き直す: テスト名を `testScrapeResultThrowsAndArchivesNothingWhenThePageIsBroken` にし、`cache:` の代わりに `archive: new FilesystemPageArchive(<一時ディレクトリ>)`、`finally` で `assertNull($archive->get(PageKey::forRace(Carbon::parse('2017-03-31'), Page::Raceresult, 24, 1)))`。

`tests/BatchScraperFailureIsolationTest.php` を書き直す: 開催場一覧をキャッシュに仕込む代わりに、`MockHttpClient` のコールバックで URL に `/index?` を含むときは `tests/fixtures/index-20170331.html` の中身を返し（`$requestCount` に数えない）、それ以外は今どおり `BROKEN_HTML` を返して数える。`STADIUM_NUMBERS` を `[18, 24]` にし（どちらも 2017-03-31 の一覧にある）、期待する失敗を `[[18, 1], [18, 2], [18, 3], [24, 1], [24, 2], [24, 3]]`、件数を今どおり 6 件と 1 件にする。`cache:` は `archive: new NullPageArchive()` に置き換える。

`tests/ScraperTest.php` と `tests/BatchScraperTest.php` の `new Scraper(httpBrowser: MockBrowser::create())` に `archive: new NullPageArchive()` を足す（システムの一時フォルダに書かない）。

`tests/Smoke/LiveSiteSmokeTest.php`: `cache: CacheFactory::createDefault(…)` を `archive: new NullPageArchive()` に置き換え、直前のコメントを「保存しないので毎回サイトから読む」旨に直す。

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/ScraperArchiveTest.php tests/ForceRefreshTest.php`
Expected: FAIL（`Unknown named parameter $archive`）

- [ ] **Step 3: `Scraper` を切り替え、キャッシュを外す**

- コンストラクタを Produces のとおりにし、`PageFetcher` へ `$archive`・`$archivePolicy`・`$logger` を渡す
- `fetch()` と `CacheKeyFactory` の利用を消す。各 `scrape*()` は検証のあと `$this->retryPolicy->run(fn(): array => $this->xxxScraper->scrape($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh))` を返す。`scrapeOddsBetType()` は `$fetch($parsedDate, $stadiumNumber, $raceNumber, $forceRefresh)` を包む（docblock の callable 型に `bool` を足す）。`scrapeStadium()` は `$this->stadiumScraper->scrape($parsedDate, $forceRefresh)` を包む
- `src/Caching/` と `tests/Caching/` を削除する
- Run: `composer remove symfony/cache psr/simple-cache`

- [ ] **Step 4: テストが通ることを確かめる**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress && composer lint && grep -rnE 'Caching|CacheInterface|CacheFactory|SimpleCache' src tests composer.json`
Expected: テスト・Psalm・lint は PASS、grep は 1 件も出ない

- [ ] **Step 5: 実サイトで確かめる**

Run: `vendor/bin/phpunit --testsuite=Smoke`
Expected: PASS（前日のレースが通しで読める）

- [ ] **Step 6: コミット**

```bash
git add -A src tests composer.json composer.lock
git commit -m "feat!: 解析後のキャッシュをやめ、保存したページから毎回解析し直す"
```

---

### Task 5: README を 13.0 に合わせる

**Files:**
- Modify: `README.md`

**Interfaces:**
- Consumes: Task 4 のコンストラクタ、Task 1 の置き方とクラス名
- Produces: なし

- [ ] **Step 1: README を書き直す**

- 冒頭の 2 点の 1 つ目「鮮度に応じたキャッシュ」を、取得したページを保存して解析し直す説明に替える。2 つ目の「レート制御・キャッシュ参照」は「レート制御・保存先」に直す。後継ライブラリへのリンクは `turnmark/scraper` から `shimomo/boatrace-php`（`https://github.com/shimomo/boatrace-php`）へ直す（リポジトリ名が変わったため）
- Requirements: `psr/simple-cache` と `symfony/cache` を消し、`psr/log: ^2.0 || ^3.0` を足す
- 「一括取得」のコード例のコメント（101 行目付近の「レート制御・キャッシュを共有したい場合」）を「レート制御・保存先を共有したい場合」に直す
- 「キャッシュ」の節を「取得したページの保存」に書き直す。含めるもの: 過去日だけ保存し当日以降は毎回取りに行くこと、置き方（Global Constraints の 2 つのパスと例 `2026/12/14/24/01/racelist.html.gz`）、容量の目安（1 ページ gzip 後およそ 10KB、オッズを除いて年 2GB ほど・含めて年 5GB ほど）、`new Scraper(archive: new FilesystemPageArchive('/path/to/archive'))` の例、置き場所はキャッシュ用のフォルダでなく消さない前提の場所を勧めること、`NullPageArchive`、`PageArchiveInterface` と `ArchivePolicyInterface` で差し替えられること、`logger:` に PSR-3 のロガーを渡す例と、保存に失敗しても結果は返り警告がログに残ること
- 「確定済み過去レースが修正された場合（`forceRefresh`）」は、キャッシュを保存したページに読み替えて残す
- 「レスポンス形状の変更とキャッシュ」の節を「返す形の変更と保存したページ」にし、毎回保存したページから解析し直すので、返す形が変わっても取り直しは起きないことを書く
- Notes の先頭に v13 の項を足す: `cache:` は `archive:`（`PageArchiveInterface`）、`CachePolicyInterface` は `ArchivePolicyInterface` に替わったこと、12.x のキャッシュは解析後の結果で HTML に戻せないので一度だけ過去分を取り直すこと、古いキャッシュのフォルダ（`CacheFactory::createDefault()` に渡したディレクトリの下の `bvp-scraper` と `bvp-scraper.v2`〜`bvp-scraper.v5`。省略していた場合は `sys_get_temp_dir()` の下の `symfony-cache/` 内）は消してよいこと、`forceRefresh: true` を固定で渡しているなら外すこと（残すと毎回取りに行く）。spec「6. 移行」の api での書き換え例をそのまま載せる

- [ ] **Step 2: 確かめる**

Run: `grep -nE 'CacheFactory|PSR-16|simple-cache|symfony/cache|bvp-scraper\.v|turnmark' README.md`
Expected: 出るのは Notes の v13 の移行手順の中だけ

- [ ] **Step 3: コミット**

```bash
git add README.md
git commit -m "docs: README を取得したページの保存（13.0）に合わせて書き直す"
```
