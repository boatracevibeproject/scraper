# BVP Scraper

[![php](https://poser.pugx.org/bvp/scraper/require/php)](https://packagist.org/packages/bvp/scraper)
[![stable](https://poser.pugx.org/bvp/scraper/v/stable)](https://packagist.org/packages/bvp/scraper)
[![license](https://poser.pugx.org/bvp/scraper/license)](https://packagist.org/packages/bvp/scraper)

[![test](https://github.com/boatracevibeproject/scraper/actions/workflows/test.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/test.yml)
[![lint](https://github.com/boatracevibeproject/scraper/actions/workflows/lint.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/lint.yml)
[![psalm](https://github.com/boatracevibeproject/scraper/actions/workflows/psalm.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/psalm.yml)
[![audit](https://github.com/boatracevibeproject/scraper/actions/workflows/audit.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/audit.yml)
[![smoke](https://github.com/boatracevibeproject/scraper/actions/workflows/smoke.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/smoke.yml)
[![keepalive](https://github.com/boatracevibeproject/scraper/actions/workflows/keepalive.yml/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/keepalive.yml)
[![dependabot-updates](https://github.com/boatracevibeproject/scraper/actions/workflows/dependabot/dependabot-updates/badge.svg)](https://github.com/boatracevibeproject/scraper/actions/workflows/dependabot/dependabot-updates)

BVP Scraper は、ボートレースの公式サイトから出走表、直前情報、オッズ、結果をスクレイピングするための PHP ライブラリです。

v10 以降は、後継ライブラリである [shimomo/boatrace-php](https://github.com/shimomo/boatrace-php) とは異なる方向性を持つ派生として、以下の 2 点に力を入れています。

- **取得したページの保存と解析し直し**: 確定済みの過去日のページは取得した HTML をそのまま保存し、解析は保存したページから毎回やり直します。返す形が変わっても、バックフィル用途で同じ日付を取り直す必要がありません。
- **インスタンス単位の並行実行**: レート制御・保存先をインスタンススコープに保持するため、プロキシやワーカーごとに複数の `Scraper` インスタンスを同一プロセス内で干渉なく並行運用できます。

## 📦 Requirements

- php: ^8.3
- nesbot/carbon: ^2.63 || ^3.0
- psr/log: ^2.0 || ^3.0
- symfony/browser-kit: ^7.0 || ^8.0
- symfony/css-selector: ^7.0 || ^8.0
- symfony/http-client: ^7.0 || ^8.0

## 💾 Installation

```bash
composer require bvp/scraper
```

## ⚡ Usage

### サポートメソッド一覧

`Scraper` はインスタンスベースの API です。静的なシングルトンファサードは提供していません（後述）。

| メソッド | 説明 | 引数 |
|---|---|---|
| `scrapeProgram($date, $stadiumNumber, $raceNumber)` | 出走表を取得 | `$date` : Carbon対応日付文字列またはCarbonインスタンス<br>`$stadiumNumber` : 1〜24<br>`$raceNumber` : 1〜12 |
| `scrapePreview($date, $stadiumNumber, $raceNumber)` | 直前情報を取得 | 同上 |
| `scrapeOdds($date, $stadiumNumber, $raceNumber)` | 全オッズ（7種）を取得 | 同上 |
| `scrapeWin` / `scrapePlace` / `scrapeExacta` / `scrapeQuinella` / `scrapeQuinellaPlace` / `scrapeTrifecta` / `scrapeTrio` | 単勝・複勝・2連単・2連複・拡連複・3連単・3連複のオッズを個別に取得 | 同上 |
| `scrapeSingle` / `scrapePair` / `scrapeTriple` | 単勝・複勝 / 2連単・2連複・拡連複 / 3連単・3連複をまとめて取得 | 同上 |
| `scrapeResult($date, $stadiumNumber, $raceNumber)` | 結果を取得 | 同上 |
| `scrapeStadium($date)` | 開催中の場を取得 | `$date` のみ |

一括取得は `BatchScraper` が提供します。メソッド名は `Scraper` と同名で、引数だけが一括用（`$stadiumNumber`/`$raceNumber` → `$stadiumNumbers`/`$raceNumbers`）になります。

| メソッド | 説明 | 引数 |
|---|---|---|
| `scrapeProgram($date, $stadiumNumbers = [], $raceNumbers = [])` | 出走表を一括取得 | `$stadiumNumbers`/`$raceNumbers` 省略時はその日開催している全場・全レース |
| `scrapePreview` / `scrapeOdds` / `scrapeResult` | 同上の一括取得版 | 同上 |
| `scrapeWin` / `scrapePlace` / `scrapeExacta` / `scrapeQuinella` / `scrapeQuinellaPlace` / `scrapeTrifecta` / `scrapeTrio` | 同上の一括取得版 | 同上 |
| `scrapeSingle` / `scrapePair` / `scrapeTriple` | 同上の一括取得版 | 同上 |

**$date の例**
- `'2025-01-01'`
- `'2025/01/01'`
- `'yesterday'`
- `Carbon::now('Asia/Tokyo')->subDay()`

文字列は、PHP のタイムゾーンの設定にかかわらず日本時間（Asia/Tokyo）で解釈します。Carbon インスタンスは、そのインスタンスが指す日付をそのまま使います。サーバーが UTC の場合、`Carbon::now()` は日本時間の 0〜9 時に前日を指すので、上の例のようにタイムゾーンを指定してください。

### 基本的な使い方

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use BVP\Scraper\Scraper;

$scraper = new Scraper();

// 出走表を取得
$program = $scraper->scrapeProgram('2025-01-01', 24, 1);

// 直前情報を取得
$preview = $scraper->scrapePreview('2025-01-01', 24, 1);

// オッズを取得
$odds = $scraper->scrapeOdds('2025-01-01', 24, 1);

// 結果を取得
$result = $scraper->scrapeResult('2025-01-01', 24, 1);

print_r($program);
print_r($preview);
print_r($odds);
print_r($result);
```

### 一括取得

```php
use BVP\Scraper\BatchScraper;

// レート制御・保存先を共有したい場合は既存の Scraper を渡す（省略時は内部で生成）
$batchScraper = new BatchScraper($scraper);

// その日開催している全場・全レースの結果を取得
$results = $batchScraper->scrapeResult('2025-01-01');

// 開催場・レースを絞り込む
$results = $batchScraper->scrapeResult('2025-01-01', [24], [1, 2, 3]);
```

#### 1レースの失敗で全体を落とさない（`onError`）

既定では、リトライを使い切ったレースが1つでもあると例外がそのまま伝播し、**そのレース以降の全場・全レースが取得されません**。メンテナンス中のように全体が落ちる場合は問題になりませんが、特定のレースだけが恒久的に壊れている場合、失うのは壊れたレースではなくその後ろに並んでいた全場です。

`onError` を渡すと、1レースの失敗はコールバックに渡されて結果から除外され、走査は続行します。ログに出すか、件数を数えて閾値で判断するかは呼び出し側で決められます。

```php
$failures = [];

$results = $batchScraper->scrapeResult('2025-01-01', onError: function (
    Throwable $throwable,
    int $stadiumNumber,
    int $raceNumber,
) use (&$failures): void {
    $failures[] = compact('stadiumNumber', 'raceNumber');
});
```

開催場一覧の解決（`scrapeStadium()`）だけは `onError` の対象外で、従来どおり例外になります。走査すべきグリッドが決まらないため、隔離のしようがないためです。

### レスポンス形式（`_source` / 変換済み値）

各フィールドは、公式サイトから取得した生の文字列（`{field}_source`）と、型変換・Enum変換済みの値（`{field}`）のペアで返されます。生データが常に残るため、変換ロジックの検証やデバッグがしやすくなっています。

```php
$result = $scraper->scrapeResult('2017-03-31', 24, 1);

// $result の抜粋
[
    'weather_number_source' => '雨',
    'weather_number' => 3,
    'wind_direction_number_source' => '南西',
    'wind_direction_number' => 11,
    'racers' => [
        1 => [
            'name' => '中辻 博訓',
            'number_source' => '3833',
            'number' => 3833,
            // ...
        ],
        // ...
    ],
];
```

数値の欄に `-` のような数値でない表記が入っているときは、0 ではなく `null` を返します。`{field}_source` がある項目では、元の表記がそちらに残ります。

`racers` は必ず 1〜6 号艇すべてを含みます。ページに載っていない艇も、キーは揃えたうえで値が `null` になります。

決着しなかった舟券（特払・不成立）は、組番の代わりに公式サイトの表記が `label` に入ります。

```php
// $result['payouts']['win'] の抜粋
[
    ['combination' => null, 'amount' => 70, 'label' => '特払'],
];
```

金額が読めなかった行は、行ごと捨てずに `amount` を `null` にして残します。組番や文言は取れているのに金額だけ取れないのは、表の状態ではなくページ構成の変化が疑われるため、痕跡を残す方針です。組番も文言も無い空欄行は従来どおり返しません。

`payouts` は 7 賭式すべてのキーを必ず含みます。払戻表が無いレースでもキーが欠けることはなく、空配列になります。

返還艇があったレースでは `remarks` に備考、`refunds` に返還された艇番が入ります（無い場合は `remarks` が `null`、`refunds` が `[]`）。

直前情報の水面気象には、**その値がいつ計測されたものか**を示す `weather_as_of_source` / `weather_as_of_race_number` / `weather_as_of_time` が入ります。公式サイトの見出し（`水面気象情報　11R時点`）をそのまま読んだもので、値そのものを見ても計測時点が分からないため、確定した値と古い値を区別するにはこれが要ります。

```php
// 12R の $preview の抜粋
[
    'weather_as_of_source' => '11R時点',
    'weather_as_of_race_number' => 11,
    'weather_as_of_time' => null,
];

// 1R の $preview の抜粋
[
    'weather_as_of_source' => '18:04現在',
    'weather_as_of_race_number' => null,
    'weather_as_of_time' => '18:04',
];
```

見出しには2つの形があり、**どちらになるかはページの状態ではなくレース番号で決まります**。

- `11R時点` … そのレースが走った時点の計測値。あるレースのページには**1つ前のレースの計測値**が載り、そこで固定されます。**1つ前のレースがまだ走っていない間は、それより古い計測値が載っています**（同じ URL が `10R時点` → `11R時点` と変わります）。したがって**保持され続ける値かどうかは `weather_as_of_race_number === $raceNumber - 1` で判定してください**
- `18:04現在` … 現在の計測値で、時計とともに言い直されます。**1R には1つ前のレースが無いため一日中この形**になり、**1R は確定しません**。開催終了後に読むと、1R が走った時点ではなく**その日の最後の計測値**が載っています

未知の文言だった場合は `weather_as_of_source` に見出しを残したまま2つの値が `null` になります（見たことのない形を「確定した値」と取り違えないため）。

直前情報の各艇には、プロペラ交換の表記 `propeller` と、部品交換の一覧 `parts` が入ります。`parts` は交換が無ければ空配列、直前情報自体が未掲載なら `null` です。数量が印字されない部品は `quantity` が `null` になります。

```php
// $preview['racers'][2]['parts'] の抜粋
[
    ['part_number_source' => 'ピストン', 'part_number' => 1, 'quantity' => 2],
    ['part_number_source' => 'シリンダ', 'part_number' => 5, 'quantity' => null],
];
```

### 取得したページの保存

過去日（日本時間（Asia/Tokyo）で今日より前の日付）のページは、取得したレスポンス本文（HTML）をそのまま gzip で保存します。解析は毎回保存したページから行うため、2 回目以降はサイトへ取りに行かず、呼び出し間隔の待ちも入りません。当日・未来日（これも日本時間で判定）は保存せず、毎回取りに行きます（レース情報自体が変動しうるため）。メンテナンス画面など、ページの骨組みが無いレスポンスや HTTP 200 以外のレスポンスは保存されません。HTTP 200 以外で保存しなかったときは、警告を `logger` に残します。

保存先のディレクトリは生成時に確認します。作成できない、または書き込めない場合は、`Scraper`（`BatchScraper`）の生成が `PageArchiveException` で失敗します。

1 ページを 1 ファイルとして、日付・競艇場・レースごとのフォルダに並べます（`{root}` は渡したディレクトリ）。ページ名は boatrace.jp の URL のパス名（`racelist` / `beforeinfo` / `raceresult` / `odds3t` / `odds3f` / `odds2tf` / `oddsk` / `oddstf`）です。

```
{root}/{YYYY}/{MM}/{DD}/index.html.gz                    開催場の一覧
{root}/{YYYY}/{MM}/{DD}/{jcd:02}/{rno:02}/{page}.html.gz  レースごとのページ
```

例: `2026/12/14/24/01/racelist.html.gz`（2026-12-14、競艇場 24、1R の出走表）。ふつうの gzip なので、`zcat` や他の言語のツールからそのまま読めます。

容量の目安は、1 ページ gzip 後でおよそ 10KB です。開催は 1 日あたり約 160 レースで、オッズを除く 3 ページ（出走表・直前情報・結果）で年 2GB ほど、オッズ（5 ページ）も含めると年 5GB ほどになります。

```php
use BVP\Scraper\Archive\FilesystemPageArchive;

// 保存先ディレクトリを指定
$scraper = new Scraper(archive: new FilesystemPageArchive('/path/to/archive'));

// 1回目: ネットワークにアクセスし、ページを保存
$scraper->scrapeResult('2017-03-31', 24, 1);

// 2回目: 保存したページから解析して即座に返る
$scraper->scrapeResult('2017-03-31', 24, 1);
```

`archive` を省略すると、一時ディレクトリの下に、実行しているユーザー専用のフォルダ（`sys_get_temp_dir()` 配下の `bvp-scraper-archive-{ユーザー ID}`）を本人だけが読み書きできる権限で作り、そこに保存します（`FilesystemPageArchive::inTemporaryDirectory()`）。一時ディレクトリはほかのユーザーと共用のことが多く、そのフォルダを握った人は返す結果を差し替えられます。そのため、同じ名前のものがリンクだったり、ほかのユーザーのものだったり、ほかのユーザーが書き込めたりするときは、`PageArchiveException` を投げます。Windows では、ユーザーごとの一時ディレクトリの下の `bvp-scraper-archive` を使い、この確認はしません。

一時ディレクトリは消えることがあるため、**キャッシュ用のフォルダではなく、消さない前提の場所を明示して渡すことを勧めます**。保存したページは何年分もたまる元データになります。`FilesystemPageArchive` は作った時点で保存先を（無ければ）作って書き込めるか確かめ、書けなければ `PageArchiveException` を投げます。渡した保存先の所有者は確かめないので、ほかのユーザーが書き込めない場所を渡してください。

保存したくない場合は `NullPageArchive` を渡します（何も保存せず、毎回取りに行きます）。

```php
use BVP\Scraper\Archive\NullPageArchive;

$scraper = new Scraper(archive: new NullPageArchive());
```

保存先（`BVP\Scraper\Archive\PageArchiveInterface`）や、保存対象の判定ロジック（`BVP\Scraper\Archive\ArchivePolicyInterface`）は差し替えられます。`PageArchiveInterface` の `get()` / `put()` は、失敗を `PageArchiveException` で知らせます。

#### 保存に失敗したとき

保存先に書けなかったり（ディスクの空き不足・権限なし）、保存したページを読めなかったりしても、スクレイピング自体は止まりません。`put()` に失敗しても取得した結果は返り、`get()` に失敗したときはそのページを取り直して上書きします。どちらも警告が `logger` に残ります。PSR-3 のロガーを渡してください（省略時は何も出しません）。

```php
$scraper = new Scraper(
    archive: new FilesystemPageArchive('/path/to/archive'),
    logger: $psr3Logger, // Psr\Log\LoggerInterface
);
```

警告のメッセージには日付・競艇場・レース・ページ名と原因が入り、同じ値が context にも入ります。保存できなかったページは、次に読むときにまた取りに行きます。ただし `forceRefresh` で取り直したページを上書きできなかったときは、前に保存したページが残り、次からもそれを返します。保存先を直してから、もう一度 `forceRefresh: true` で取り直してください。

#### 確定済み過去レースが修正された場合（`forceRefresh`）

ごく稀に、公式サイト側で確定済みの過去レースのデータに修正が入ることがあります。そのような場合は `forceRefresh: true` を指定すると、保存したページを無視してネットワークから再取得し、その内容で保存したページを上書きします。上書きできれば、以降の通常呼び出しは上書き後の値を返します（上書きできなかったときは前の「保存に失敗したとき」を参照）。

```php
// 保存したページを無視して再取得し、保存したページも上書きする
$scraper->scrapeResult('2017-03-31', 24, 1, forceRefresh: true);
```

`forceRefresh` は `Scraper`/`BatchScraper` の全ての `scrape*()` メソッドに指定できます（`BatchScraper` に指定した場合、開催場一覧の解決も含めて一括分すべてが再取得されます）。

公式サイトの一時的な不具合で、骨組みはあるのに中身が欠けたページを保存してしまい、そのページの解析が失敗し続けるときも、同じく `forceRefresh: true` で取り直してください。保存したページはサイトへ取りに行かずに使うため、通常の呼び出しを繰り返しても直りません。

#### 返す形の変更と保存したページ

保存するのは解析前の HTML で、解析は毎回保存したページから行います。そのため、レスポンスのキーや値の意味が変わるリリースでも、取り直しは起きません。保存済みの過去日のページを取り直すのは、`forceRefresh` を指定したときだけです。

### 並行実行・マルチテナンシー

レート制御はインスタンスごとに保持されるため、プロキシやアカウントが異なる複数の `Scraper` インスタンスを同一プロセス内で並行運用しても、互いのペース配分を食い合いません。

```php
use BVP\Scraper\RateLimiting\ThrottleRateLimiter;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\HttpClient;

// ワーカー1: プロキシA経由で今日分を取得（3秒間隔）
$scraperA = new Scraper(
    httpBrowser: new HttpBrowser(HttpClient::create(['proxy' => 'http://proxy-a:8080'])),
    rateLimiter: new ThrottleRateLimiter(3.0),
);

// ワーカー2: プロキシB経由で過去分をバックフィル（1秒間隔）
$scraperB = new Scraper(
    httpBrowser: new HttpBrowser(HttpClient::create(['proxy' => 'http://proxy-b:8080'])),
    rateLimiter: new ThrottleRateLimiter(1.0),
);

// 両者は独立したレート状態を持つため、同一プロセス内で並行運用しても
// 互いのペース配分を食い合わない
```

### タイムアウト

既定の HTTP クライアントにはタイムアウトの指定がありません（Symfony の既定値＝`default_socket_timeout`、多くの環境で 60 秒。総時間の上限 `max_duration` は無制限）。応答が返らない場合、1回の試行あたり最大でこの時間ブロックし、さらにリトライ回数だけ繰り返します（リトライはページ単位で、オッズのように複数ページを読む場合も、取得できたページは取り直しません）。一括取得で1日分を走査する用途では、明示的に指定することを推奨します。

`HttpBrowserFactory::create()` に自前のクライアントを渡せば、このライブラリの UA 偽装ヘッダを維持したままトランスポート設定だけを差し替えられます。

```php
use BVP\Scraper\Factories\HttpBrowserFactory;
use Symfony\Component\HttpClient\HttpClient;

$scraper = new Scraper(
    httpBrowser: HttpBrowserFactory::create(httpClient: HttpClient::create([
        'timeout' => 15.0,
        'max_duration' => 30.0,
    ])),
);
```

### ブラウザ偽装と Chrome バージョンの自動追従

`HttpBrowserFactory` が UA と `Sec-*` ヘッダを詰めているのは体裁のためではありません。boatrace.jp は Akamai の背後にあり、**ブラウザらしくないリクエストを拒否ではなく「8〜10 秒待たせて 200 で返す」形で扱います**（`server-timing: edge; dur=8000` として応答自身が申告します。オリジンの処理時間は常に数十ミリ秒です）。エラーにならないため、遅いだけの正常動作に見えてしまいます。

判定軸は 2 つで、どちらを外しても同じ遅延に落ちます。

- **`Sec-CH-UA` 群と `Sec-Fetch` 群のいずれか**（両方欠けると遅延）と `Accept-Language`
- **UA が名乗る Chrome のメジャーバージョン**。これには下限があり、しかも Chrome のリリース暦に追従して上がっていきます（2026-08-07 の実測では 145 が遅延・146 以降が正常）

そのため、このライブラリはバージョンを固定せず**日付から外挿します**。Chrome のリリース周期（2026-09-08 の 153 から 2 週ごと）に合わせて 1 つずつ繰り上げ、さらに少し先行した値を名乗ります。1 つ足りないだけで全リクエストが 9 秒になる一方、多く名乗るぶんには不利益が無い（実測では存在しないバージョンでも正常に応答する）ため、正確さよりも「下回らないこと」に寄せた設計です。

```php
BVP\Scraper\Factories\HttpBrowserFactory::chromeMajorVersion(); // 例: 163（2026-12-29 時点）
```

固定したい場合や、別の値を名乗らせたい場合は `$extraParameters` で上書きできます。

```php
HttpBrowserFactory::create([
    'HTTP_USER_AGENT' => 'Mozilla/5.0 ... Chrome/163.0.0.0 Safari/537.36',
]);
```

なお、この外挿が守るのは上記のルールだけです。別の理由（未知のヘッダ要求など）で遅延が発生した場合は追従できないため、`server-timing: edge; dur` を監視することを推奨します。

## ⚠️ Notes

- v13 は破壊的変更を含みます。取得したページを保存して解析し直す仕組みに替わり、解析後のキャッシュ（`CacheFactory`、`psr/simple-cache`、`symfony/cache`）をやめました。レスポンスのキーは 12.2 と同じです。v12 から上げる場合は以下を確認してください。
  - 次の値が 12.2 から変わりました。
    - 数値の欄が `-` など数値でない表記のとき、`0` / `0.0` ではなく `null` を返します（`average_start_timing` や `exhibition_time` など）。`float` / `int` として型宣言している箇所は `?float` / `?int` に変更が必要です。
    - `subtitle` に空白が含まれるとき、最初の空白で切らずに全体を返します。
  - `'today'` / `'yesterday'` などの日付の文字列を、PHP のタイムゾーンの設定ではなく日本時間で解釈するようになりました。
  - `Scraper` の `cache:`（PSR-16）は `archive:`（`PageArchiveInterface`）に、`CachePolicyInterface` / `DateBasedCachePolicy` は `ArchivePolicyInterface` / `DateBasedArchivePolicy` に替わりました。ロガーを渡す `logger:` が加わっています。`cache:` を渡したままだと未知の引数としてエラーになるので、黙ってキャッシュ無しで動くことはありません。

    ```php
    use BVP\Scraper\Archive\FilesystemPageArchive;

    // 12.x
    cache: CacheFactory::createDefault(storage_path('framework/cache/bvp-scraper')),
    // 13.0
    archive: new FilesystemPageArchive(storage_path('app/bvp-scraper-archive')),
    logger: logger(), // 保存に失敗しても結果は返るため、警告はロガー経由でのみ分かります
    ```
  - 12.x のキャッシュは解析後の結果で HTML に戻せないため使えず、過去分は**一度だけ**取り直しになります。返す形の変更による取り直しは、これが最後です。
  - 古いキャッシュのフォルダは自動では消えません。消してかまいません。`CacheFactory::createDefault()` に渡したディレクトリの下の `bvp-scraper` と `bvp-scraper.v2`〜`bvp-scraper.v5` です。ディレクトリを省略していた場合は、`sys_get_temp_dir()` の下の `symfony-cache/` の中にあります。
  - `BatchScraper` に `forceRefresh: true` を固定で渡しているなら外してください。残すと、保存したページがあっても毎回サイトへ取りに行きます。
- v12.2 で直前情報に `weather_as_of_source` / `weather_as_of_race_number` / `weather_as_of_time` が加わりました。既存のキーは変わりませんが、**キャッシュの名前空間が変わるため、蓄積済みの過去日キャッシュは参照されなくなり再取得が発生します**（新しいキーを持たない古いキャッシュが、値が `null` の応答として静かに返るのを避けるため）。バックフィル用途で大量にためている場合は、レート制限のもとで再取得にかかる時間を見込んでください。
- v12 は破壊的変更を含みます。v11 から上げる場合は以下を確認してください。
  - 金額が読めなかった払戻行を、行ごと捨てずに `amount => null` で返すようになりました。`payouts` の行数が従来より増えることがあり、`amount` を `int` として型宣言している箇所は `?int` に変更が必要です。
  - 非推奨だった `Scraper` 側の `scrape*Bulk()`（`scrapeProgramBulk` など 14 メソッド）を削除しました。`BatchScraper` の同名メソッドへ移行してください。動作は同一です。
  - キャッシュの名前空間が変わるため、蓄積済みの過去日キャッシュは参照されなくなり、再取得が発生します。バックフィル用途で大量にためている場合は、レート制限のもとで再取得にかかる時間を見込んでください。
- v11 はレスポンススキーマの破壊的変更を含みます。v10 から上げる場合は以下を確認してください。
  - `payouts` の各行に `label` が加わりました。特払・不成立の行では `combination` が `null` になるため、`string` として型宣言している箇所は `?string` に変更が必要です。
  - 数値でないオッズ（出走取消の文言など）と、欠損した払戻金額は `0` / `0.0` ではなく `null` を返すようになりました。`float` / `int` として型宣言している箇所は同様に変更が必要です。
  - `racers` は常に 1〜6 号艇すべてを含みます。従来はページに載っていない艇のキー自体が欠落していました。
  - 結果に `remarks` / `refunds`、直前情報に `propeller` / `parts` が加わりました。
  - キャッシュの名前空間が変わるため、蓄積済みの過去日キャッシュは参照されなくなり、再取得が発生します。バックフィル用途で大量にためている場合は、レート制限のもとで再取得にかかる時間を見込んでください。
- v10 は v6 との後方互換性を意図的に持たない大きな設計変更（インスタンスベース API・レスポンススキーマの変更）を含みます。v6 のまま利用する場合は `bvp/scraper: ^6.0` に固定してください。
- **スクレイピング対象の公式サイトの構造が変更された場合**、正しくデータを取得できなくなる可能性があります。
- 利用時は対象サイトの利用規約を遵守してください。

## 📄 License

BVP Scraper は [MIT license](LICENSE) の元で公開されています。
