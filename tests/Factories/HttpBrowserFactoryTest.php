<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Factories;

use BVP\Scraper\Factories\HttpBrowserFactory;
use Carbon\CarbonImmutable as Carbon;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author shimomo
 */
final class HttpBrowserFactoryTest extends TestCase
{
    /**
     * The lowest Chrome major boatrace.jp's edge served without the 8–10s
     * tarpit when this was measured (2026-08-07). Anything below it cost ~9s
     * per request, so the claimed version must never fall back to it.
     *
     * @var int
     */
    private const int MEASURED_TARPIT_FLOOR = 146;

    /**
     * The day each major reaches stable, as published on 2026-12-29 at
     * https://chromiumdash.appspot.com/schedule. The two-week cycle starts at
     * 153; the longer gaps after it are the holiday breaks.
     *
     * @var non-empty-array<int, non-empty-string>
     */
    private const array STABLE_DATES = [
        151 => '2026-07-28',
        152 => '2026-08-25',
        153 => '2026-09-08',
        154 => '2026-09-22',
        155 => '2026-10-06',
        156 => '2026-10-20',
        157 => '2026-11-03',
        158 => '2026-11-17',
        159 => '2026-12-08',
        160 => '2027-01-05',
        161 => '2027-01-19',
        162 => '2027-02-02',
        163 => '2027-02-16',
        164 => '2027-03-02',
        165 => '2027-03-16',
        166 => '2027-03-30',
        168 => '2027-04-27',
        170 => '2027-05-25',
    ];

    public function testClaimsTheAnchorVersionOnTheAnchorDate(): void
    {
        $this->assertSame(
            153 + 2,
            HttpBrowserFactory::chromeMajorVersion(Carbon::parse('2026-09-08')),
        );
    }

    /**
     * Two weeks per stable major is the whole basis of the extrapolation.
     */
    public function testAdvancesOneMajorEveryTwoWeeks(): void
    {
        $anchor = Carbon::parse('2026-09-08');

        $this->assertSame(155, HttpBrowserFactory::chromeMajorVersion($anchor->addDays(13)));
        $this->assertSame(156, HttpBrowserFactory::chromeMajorVersion($anchor->addDays(14)));
        $this->assertSame(181, HttpBrowserFactory::chromeMajorVersion($anchor->addDays(365)));
    }

    /**
     * Checks the extrapolation against the real calendar rather than against
     * its own arithmetic: a cadence that no longer matches Chrome's falls
     * behind here, which is how the former four-week one went wrong. The upper
     * bound keeps the claim from running implausibly far ahead.
     */
    public function testKeepsAheadOfThePublishedStableSchedule(): void
    {
        foreach (self::STABLE_DATES as $stableMajor => $stableDate) {
            $claimed = HttpBrowserFactory::chromeMajorVersion(Carbon::parse($stableDate));

            $this->assertGreaterThan($stableMajor, $claimed, $stableDate);
            $this->assertLessThanOrEqual($stableMajor + 4, $claimed, $stableDate);
        }
    }

    /**
     * Walking the version backwards is the one direction that costs ~9s per
     * request, so a clock behind the anchor must clamp rather than subtract.
     */
    public function testNeverGoesBackwardsBeforeTheAnchor(): void
    {
        $this->assertSame(155, HttpBrowserFactory::chromeMajorVersion(Carbon::parse('2020-01-01')));
    }

    /**
     * Guards the property the whole design rests on: overshooting is free,
     * undershooting is a cliff.
     */
    public function testStaysAboveTheMeasuredTarpitFloorForTheNextDecade(): void
    {
        $anchor = Carbon::parse('2026-09-08');

        for ($days = 0; $days <= 3650; $days += 7) {
            $this->assertGreaterThanOrEqual(
                self::MEASURED_TARPIT_FLOOR,
                HttpBrowserFactory::chromeMajorVersion($anchor->addDays($days)),
            );
        }
    }

    /**
     * A real Chrome never disagrees with itself. Akamai does not check this
     * today (a UA/Sec-CH-UA mismatch was served fast), but sending a
     * contradiction is free to avoid and not free to be caught on.
     */
    public function testUserAgentAndClientHintAgreeOnTheVersion(): void
    {
        $httpBrowser = HttpBrowserFactory::create();
        $major = HttpBrowserFactory::chromeMajorVersion();

        $this->assertStringContainsString(
            "Chrome/{$major}.0.0.0",
            (string) $httpBrowser->getServerParameter('HTTP_USER_AGENT'),
        );
        $this->assertStringContainsString(
            "\"Google Chrome\";v=\"{$major}\"",
            (string) $httpBrowser->getServerParameter('HTTP_SEC_CH_UA'),
        );
    }

    /**
     * Dropping either Sec-* group is what put a current-UA request into the
     * tarpit, so their presence is part of the contract, not styling.
     */
    public function testSendsTheHeadersThatKeepTheRequestOutOfTheTarpit(): void
    {
        $httpBrowser = HttpBrowserFactory::create();

        foreach ([
            'HTTP_SEC_CH_UA',
            'HTTP_SEC_CH_UA_PLATFORM',
            'HTTP_SEC_CH_UA_MOBILE',
            'HTTP_SEC_FETCH_SITE',
            'HTTP_SEC_FETCH_MODE',
            'HTTP_SEC_FETCH_USER',
            'HTTP_SEC_FETCH_DEST',
        ] as $header) {
            $this->assertNotSame('', (string) $httpBrowser->getServerParameter($header), $header);
        }
    }

    public function testSpoofsTheUserAgentByDefault(): void
    {
        $httpBrowser = HttpBrowserFactory::create();

        $this->assertStringContainsString(
            'Chrome/',
            (string) $httpBrowser->getServerParameter('HTTP_USER_AGENT'),
        );
    }

    public function testExtraParametersOverrideTheDefaults(): void
    {
        $httpBrowser = HttpBrowserFactory::create(['HTTP_USER_AGENT' => 'custom-agent']);

        $this->assertSame('custom-agent', $httpBrowser->getServerParameter('HTTP_USER_AGENT'));
    }

    /**
     * The injected client must actually carry the requests — that is the
     * whole point of the parameter (it is how a caller imposes a timeout) —
     * and it must not cost the caller the UA spoofing done here.
     */
    public function testUsesTheInjectedHttpClientWhileKeepingTheSpoofedHeaders(): void
    {
        $requestedUrls = [];

        $mockHttpClient = new MockHttpClient(
            function (string $method, string $url) use (&$requestedUrls): MockResponse {
                $requestedUrls[] = $url;

                return new MockResponse('<html><body>ok</body></html>');
            }
        );

        $httpBrowser = HttpBrowserFactory::create(httpClient: $mockHttpClient);
        $httpBrowser->request('GET', 'https://www.boatrace.jp/');

        $this->assertSame(['https://www.boatrace.jp/'], $requestedUrls);
        $this->assertStringContainsString(
            'Chrome/',
            (string) $httpBrowser->getServerParameter('HTTP_USER_AGENT'),
        );
    }
}
