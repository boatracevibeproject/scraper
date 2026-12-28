<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Parsers;

use BVP\Scraper\Parsers\ProgramParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class ProgramParserTest extends TestCase
{
    /**
     * @param string $value
     * @param ?string $subtitle
     * @param ?string $distanceSource
     * @param ?int $distance
     * @return void
     */
    #[DataProvider('subtitleAndDistanceProvider')]
    public function testParseSubtitleAndDistance(
        string $value,
        ?string $subtitle,
        ?string $distanceSource,
        ?int $distance,
    ): void {
        $this->assertSame([
            'subtitle' => $subtitle,
            'distance_source' => $distanceSource,
            'distance' => $distance,
        ], ProgramParser::parseSubtitleAndDistance($value));
    }

    /**
     * @return array<non-empty-string, array{string, ?string, ?string, ?int}>
     */
    public static function subtitleAndDistanceProvider(): array
    {
        return [
            'one word' => ['予選 1800m', '予選', '1800m', 1800],
            'a subtitle holding a space' => ['ドリーム戦 第2 1800m', 'ドリーム戦 第2', '1800m', 1800],
            'a subtitle holding several spaces' => ['一般 進入 固定 1200m', '一般 進入 固定', '1200m', 1200],
            'no distance' => ['予選', '予選', null, null],
            'a subtitle holding a space and no distance' => ['ドリーム戦 第2', 'ドリーム戦 第2', null, null],
            'no subtitle' => ['1800m', null, '1800m', 1800],
        ];
    }

    /**
     * A dash is not a number, and zero would read as a perfect start.
     */
    public function testReportsAPlaceholderAverageStartTimingAsMissing(): void
    {
        $this->assertSame([
            'flying_count_source' => 'F0',
            'flying_count' => 0,
            'late_count_source' => 'L0',
            'late_count' => 0,
            'average_start_timing' => null,
        ], ProgramParser::parseFlyingCountAndLateCountAndAverageStartTiming('F0 L0 -'));
    }

    public function testReportsPlaceholderRatesAndNumbersAsMissing(): void
    {
        $this->assertSame([
            'national_win_rate' => null,
            'national_top_2_percent' => null,
            'national_top_3_percent' => null,
        ], ProgramParser::parseNationalWinRateAndNationalTop23Percent('- - -'));
        $this->assertSame([
            'motor_number' => null,
            'motor_top_2_percent' => null,
            'motor_top_3_percent' => null,
        ], ProgramParser::parseMotorNumberAndMotorTop23Percent('- - -'));
    }

    public function testKeepsAPrintedZero(): void
    {
        $this->assertSame([
            'local_win_rate' => 0.0,
            'local_top_2_percent' => 0.0,
            'local_top_3_percent' => 0.0,
        ], ProgramParser::parseLocalWinRateAndLocalTop23Percent('0.00 0.00 0.00'));
    }
}
