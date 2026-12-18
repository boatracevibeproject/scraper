<?php

declare(strict_types=1);

namespace BVP\Scraper\Scrapers;

use BVP\Scraper\Archive\Page;
use BVP\Scraper\Archive\PageKey;
use BVP\Scraper\Contracts\Scraper;
use BVP\Scraper\Converters\Converter;
use BVP\Scraper\Enums\Place;
use BVP\Scraper\Filters\Filter;
use BVP\Scraper\Filters\WindDirectionFilter;
use BVP\Scraper\Parsers\Parser;
use BVP\Scraper\Parsers\ResultParser;
use Carbon\CarbonInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @author shimomo
 */
final class ResultScraper extends BaseScraper implements Scraper
{
    /**
     * Every key a racer entry carries, in the order the two passes of
     * {@see self::scrapeRacers()} fill them in. Used to shape the entries for
     * a race whose result table is not published yet.
     *
     * @var non-empty-list<non-empty-string>
     */
    private const array RACER_KEYS = [
        'entry_number',
        'course_number',
        'start_timing_source',
        'start_timing',
        'place_number_source',
        'place_number',
        'number_source',
        'number',
        'name',
    ];

    /**
     * @var int<0, 1>
     */
    private int $baseLevel = 0;

    /**
     * @param \Carbon\CarbonInterface $date
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @param bool $forceRefresh
     * @return array<non-empty-string, mixed>
     */
    #[\Override]
    public function scrape(CarbonInterface $date, int $stadiumNumber, int $raceNumber, bool $forceRefresh = false): array
    {
        $scraper = $this->fetchPage(PageKey::forRace($date, Page::Raceresult, $stadiumNumber, $raceNumber), $forceRefresh);

        $levelFormat = '%s/div[2]/div[3]/ul/li';
        $levelXPath = sprintf($levelFormat, $this->baseXPath);

        $this->baseLevel = 0;
        if (Filter::byXPath($scraper, $levelXPath) !== null) {
            $this->baseLevel = 1;
        }

        $windSpeedFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[3]/div/span[2]';
        $windSpeedXPath = sprintf($windSpeedFormat, $this->baseXPath, $this->baseLevel + 6);
        $windSpeed = ResultParser::parseWindSpeed(Filter::byXPath($scraper, $windSpeedXPath));

        $windDirectionFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[4]/p';
        $windDirectionXPath = sprintf($windDirectionFormat, $this->baseXPath, $this->baseLevel + 6);
        $windDirection = ResultParser::parseWindDirection(WindDirectionFilter::byXPath($scraper, $windDirectionXPath));

        $waveHeightFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[6]/div/span[2]';
        $waveHeightXPath = sprintf($waveHeightFormat, $this->baseXPath, $this->baseLevel + 6);
        $waveHeight = ResultParser::parseWaveHeight(Filter::byXPath($scraper, $waveHeightXPath));

        $weatherFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[2]/div/span';
        $weatherXPath = sprintf($weatherFormat, $this->baseXPath, $this->baseLevel + 6);
        $weather = ResultParser::parseWeather(Filter::byXPath($scraper, $weatherXPath));

        $airTemperatureFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[1]/div/span[2]';
        $airTemperatureXPath = sprintf($airTemperatureFormat, $this->baseXPath, $this->baseLevel + 6);
        $airTemperature = ResultParser::parseAirTemperature(Filter::byXPath($scraper, $airTemperatureXPath));

        $waterTemperatureFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[1]/div/div[1]/div[5]/div/span[2]';
        $waterTemperatureXPath = sprintf($waterTemperatureFormat, $this->baseXPath, $this->baseLevel + 6);
        $waterTemperature = ResultParser::parseWaterTemperature(Filter::byXPath($scraper, $waterTemperatureXPath));

        $techniqueFormat = '%s/div[2]/div[%d]/div[2]/div[1]/div[2]/div[2]/table/tbody/tr/td';
        $techniqueXPath = sprintf($techniqueFormat, $this->baseXPath, $this->baseLevel + 6);
        $technique = ResultParser::parseTechnique(Filter::byXPath($scraper, $techniqueXPath));

        $remarksFormat = '%s/div[2]/div[%d]/div[2]/div[2]/table/tbody/tr/td';
        $remarksXPath = sprintf($remarksFormat, $this->baseXPath, $this->baseLevel + 6);
        $remarks = ResultParser::parseRemarks(Filter::byXPath($scraper, $remarksXPath));

        $response = [];

        $response['date'] = $date->format('Y-m-d');
        $response['stadium_number'] = $stadiumNumber;
        $response['race_number'] = $raceNumber;

        $response += $windSpeed;
        $response += $windDirection;
        $response += $waveHeight;
        $response += $weather;
        $response += $airTemperature;
        $response += $waterTemperature;
        $response += $technique;
        $response += $remarks;

        $response += $this->scrapeRacers($scraper);
        $response += $this->scrapePayouts($scraper);
        $response += $this->scrapeRefunds($scraper);

        return $response;
    }

    /**
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return array<non-empty-string, mixed>
     */
    private function scrapeRacers(Crawler $scraper): array
    {
        $racers = $this->hasResultTable($scraper) ? $this->scrapeResultTable($scraper) : [];

        $template = array_fill_keys(self::RACER_KEYS, null);

        $response = ['racers' => []];

        foreach (range(1, 6) as $entryNumberKey) {
            $response['racers'][$entryNumberKey] = array_replace($template, [
                'entry_number' => $entryNumberKey,
            ], $racers[$entryNumberKey] ?? []);
        }

        return $response;
    }

    /**
     * The page splits a boat across two tables. The start display is ordered by
     * course, so a boat's course is the row it stands in rather than anything
     * printed; the result table is ordered by finishing place. Both are read
     * into the same boat, keyed by entry number.
     *
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return array<int, array<non-empty-string, mixed>>
     */
    private function scrapeResultTable(Crawler $scraper): array
    {
        $response = [];

        foreach (range(1, 6) as $index) {
            $entryNumberFormat = '%s/div[2]/div[%d]/div[2]/div/table/tbody/tr[%s]/td/div/span[1]';
            $entryNumberXPath = sprintf($entryNumberFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $entryNumber = Parser::parseEntryNumber(Filter::byXPath($scraper, $entryNumberXPath));

            $course = ['course_number' => $index];

            $startTimingFormat = '%s/div[2]/div[%d]/div[2]/div/table/tbody/tr[%s]/td/div/span[3]/span';
            $startTimingXPath = sprintf($startTimingFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $startTiming = ResultParser::parseStartTiming(Filter::byXPath($scraper, $startTimingXPath));

            if (!isset($entryNumber['entry_number'])) {
                $entryNumber['entry_number'] = $index;
                $course['course_number'] = null;
            }

            $entryNumberKey = $entryNumber['entry_number'];

            if (!in_array($entryNumberKey, range(1, 6), true)) {
                continue;
            }

            $response[$entryNumberKey] ??= [];
            $response[$entryNumberKey] += $entryNumber;
            $response[$entryNumberKey] += $course;
            $response[$entryNumberKey] += $startTiming;
        }

        foreach (range(1, 6) as $index) {
            $placeFormat = '%s/div[2]/div[%d]/div[1]/div/table/tbody[%s]/tr/td[1]';
            $placeXPath = sprintf($placeFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $place = ResultParser::parsePlace(Filter::byXPath($scraper, $placeXPath));

            $entryNumberFormat = '%s/div[2]/div[%d]/div[1]/div/table/tbody[%s]/tr/td[2]';
            $entryNumberXPath = sprintf($entryNumberFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $entryNumber = Parser::parseEntryNumber(Filter::byXPath($scraper, $entryNumberXPath));

            $numberFormat = '%s/div[2]/div[%d]/div[1]/div/table/tbody[%s]/tr/td[3]/span[1]';
            $numberXPath = sprintf($numberFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $number = Parser::parseNumber(Filter::byXPath($scraper, $numberXPath));

            $nameFormat = '%s/div[2]/div[%d]/div[1]/div/table/tbody[%s]/tr/td[3]/span[2]';
            $nameXPath = sprintf($nameFormat, $this->baseXPath, $this->baseLevel + 5, $index);
            $name = Parser::parseName(Filter::byXPath($scraper, $nameXPath));

            if (!isset($entryNumber['entry_number'])) {
                $entryNumber['entry_number'] = $index;
            }

            $entryNumberKey = $entryNumber['entry_number'];

            if (!in_array($entryNumberKey, range(1, 6), true)) {
                continue;
            }

            $response[$entryNumberKey] ??= [];
            $response[$entryNumberKey] += $entryNumber;
            $response[$entryNumberKey] += $place;
            $response[$entryNumberKey] += $number;
            $response[$entryNumberKey] += $name;
        }

        return $response;
    }

    /**
     * The result table is not published for the first few dozen minutes after
     * a race is confirmed, while the payout table already is. That drops one
     * section from the page and shifts div[$baseLevel + 5] onto the payout
     * table, so verify the value read as the place is one the enum knows
     * before trusting the section.
     *
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return bool
     */
    private function hasResultTable(Crawler $scraper): bool
    {
        $placeFormat = '%s/div[2]/div[%d]/div[1]/div/table/tbody[1]/tr/td[1]';
        $placeXPath = sprintf($placeFormat, $this->baseXPath, $this->baseLevel + 5);
        $placeSource = Filter::byXPath($scraper, $placeXPath);

        if ($placeSource === null) {
            return false;
        }

        $shortNames = array_map(fn(Place $case): string => $case->shortName(), Place::cases());

        return in_array($placeSource, $shortNames, true);
    }

    /**
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * Every bet type is always present, because {@see self::scrapeAllCombinations()}
     * always returns all seven — a race with no payout table at all yields seven
     * empty lists rather than a missing key, so a caller never has to test for one.
     *
     * @return array{
     *     payouts: array{
     *         trifecta: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         trio: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         exacta: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         quinella: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         quinella_place: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         win: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *         place: list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>,
     *     }
     * }
     */
    private function scrapePayouts(Crawler $scraper): array
    {
        $combinations = $this->scrapeAllCombinations($scraper);
        $amounts = $this->scrapeAllAmounts($scraper);

        return [
            'payouts' => [
                'trifecta' => $this->toPayoutRows($combinations['trifecta'], $amounts['trifecta']),
                'trio' => $this->toPayoutRows($combinations['trio'], $amounts['trio']),
                'exacta' => $this->toPayoutRows($combinations['exacta'], $amounts['exacta']),
                'quinella' => $this->toPayoutRows($combinations['quinella'], $amounts['quinella']),
                'quinella_place' => $this->toPayoutRows(
                    $combinations['quinella_place'],
                    $amounts['quinella_place'],
                ),
                'win' => $this->toPayoutRows($combinations['win'], $amounts['win']),
                'place' => $this->toPayoutRows($combinations['place'], $amounts['place']),
            ],
        ];
    }

    /**
     * Pairs one bet type's combinations with its amounts by row position.
     *
     * @param list<array{combination: ?string, label: ?string}> $combinations
     * @param list<?int<0, max>> $amounts
     * @return list<array{combination: ?string, amount: ?int<0, max>, label: ?string}>
     */
    private function toPayoutRows(array $combinations, array $amounts): array
    {
        $rows = [];

        foreach ($combinations as $index => $combination) {
            if ($combination['combination'] === null && $combination['label'] === null) {
                continue;
            }

            // A row whose combination reads but whose amount does not points at the page
            // having shifted rather than at the state of the table. Dropping the row would
            // take the evidence with it, so it is kept with the amount left missing.
            $rows[] = [
                'combination' => $combination['combination'],
                'amount' => $amounts[$index] ?? null,
                'label' => $combination['label'],
            ];
        }

        return $rows;
    }

    /**
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return array{
     *     trifecta: list<array{combination: ?string, label: ?string}>,
     *     trio: list<array{combination: ?string, label: ?string}>,
     *     exacta: list<array{combination: ?string, label: ?string}>,
     *     quinella: list<array{combination: ?string, label: ?string}>,
     *     quinella_place: list<array{combination: ?string, label: ?string}>,
     *     win: list<array{combination: ?string, label: ?string}>,
     *     place: list<array{combination: ?string, label: ?string}>,
     * }
     */
    private function scrapeAllCombinations(Crawler $scraper): array
    {
        return [
            'trifecta' => $this->scrapeCombinations($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[1]/tr[1]/td[2]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[1]/tr[2]/td[1]',
            ], range(1, 5)),
            'trio' => $this->scrapeCombinations($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[2]/tr[1]/td[2]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[2]/tr[2]/td[1]',
            ], range(1, 5)),
            'exacta' => $this->scrapeCombinations($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[1]/td[2]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[2]/td[1]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[3]/td[1]',
            ], range(1, 3)),
            'quinella' => $this->scrapeCombinations($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[1]/td[2]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[2]/td[1]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[3]/td[1]',
            ], range(1, 3)),
            'quinella_place' => $this->scrapeCombinations($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[1]/td[2]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[2]/td[1]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[3]/td[1]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[4]/td[1]',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[5]/td[1]',
            ], range(1, 3)),
            'win' => $this->scrapeCombinations($scraper, [
                '%s//div[2]/div[%d]/div[1]/div/table/tbody[6]/tr[1]/td[2]',
                '%s//div[2]/div[%d]/div[1]/div/table/tbody[6]/tr[2]/td[1]',
            ], range(1, 1)),
            'place' => $this->scrapeCombinations($scraper, [
                '%s//div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[1]/td[2]',
                '%s//div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[2]/td[1]',
                '%s//div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[3]/td[1]',
            ], range(1, 1)),
        ];
    }

    /**
     * A bet type whose combination was never settled carries no entry number
     * spans and prints a label instead. Both 特払 (the bet type stands but no
     * ticket won) and 不成立 (refunded boats left the bet type unsettled) read
     * that way, and used to be dropped as an empty combination. Listing the
     * known labels would drop the next unknown one, so the text of the cell is
     * passed through as is and the reading is left to the caller.
     *
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @param list<non-empty-string> $templates
     * @param list<int> $indexes
     * @return list<array{combination: ?string, label: ?string}>
     */
    private function scrapeCombinations(Crawler $scraper, array $templates, array $indexes): array
    {
        $response = [];

        foreach ($templates as $template) {
            $cellXPath = sprintf($template, $this->baseXPath, $this->baseLevel + 6);

            $values = [];

            foreach ($indexes as $index) {
                $values[] = Filter::byXPath($scraper, sprintf('%s/div/div/span[%d]', $cellXPath, $index));
            }

            $combination = implode($values);

            if ($combination !== '') {
                $response[] = ['combination' => $combination, 'label' => null];

                continue;
            }

            // An empty cell holds only &nbsp;, which trims down to an empty string.
            $label = Filter::byXPath($scraper, $cellXPath);

            $response[] = [
                'combination' => null,
                'label' => $label !== null && $label !== '' ? $label : null,
            ];
        }

        return $response;
    }

    /**
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return array{
     *     trifecta: list<?int<0, max>>,
     *     trio: list<?int<0, max>>,
     *     exacta: list<?int<0, max>>,
     *     quinella: list<?int<0, max>>,
     *     quinella_place: list<?int<0, max>>,
     *     win: list<?int<0, max>>,
     *     place: list<?int<0, max>>,
     * }
     */
    private function scrapeAllAmounts(Crawler $scraper): array
    {
        return [
            'trifecta' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[1]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[1]/tr[2]/td[2]/span',
            ]),
            'trio' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[2]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[2]/tr[2]/td[2]/span',
            ]),
            'exacta' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[2]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[3]/tr[3]/td[2]/span',
            ]),
            'quinella' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[2]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[4]/tr[3]/td[2]/span',
            ]),
            'quinella_place' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[2]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[3]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[4]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[5]/tr[5]/td[2]/span',
            ]),
            'win' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[6]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[6]/tr[2]/td[2]/span',
            ]),
            'place' => $this->scrapeAmounts($scraper, [
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[1]/td[3]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[2]/td[2]/span',
                '%s/div[2]/div[%d]/div[1]/div/table/tbody[7]/tr[3]/td[2]/span',
            ]),
        ];
    }

    /**
     * A missing or blank amount cell is not a payout of zero. Casting it would
     * give one, and the row would then be reported as if the bet type paid
     * nothing, so it is reported as missing instead.
     *
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @param list<non-empty-string> $templates
     * @return list<?int<0, max>>
     */
    private function scrapeAmounts(Crawler $scraper, array $templates): array
    {
        return array_map(function (string $template) use ($scraper): ?int {
            $value = Filter::byXPath($scraper, sprintf($template, $this->baseXPath, $this->baseLevel + 6));

            if ($value === null) {
                return null;
            }

            $value = str_replace(',', '', str_replace('¥', '', $value));

            if (!is_numeric($value)) {
                return null;
            }

            $value = Converter::toIntStrict($value);

            return $value >= 0 ? $value : null;
        }, $templates);
    }

    /**
     * Read the refunded boats, that is the boats whose stakes are returned
     * after a false start, a late start or a withdrawal. The table is published
     * as empty cells even when nothing was refunded, so an empty list is the
     * normal case. The entry numbers are laid out three per row across two
     * rows, and the leftover cells are filled with blank spans.
     *
     * @param \Symfony\Component\DomCrawler\Crawler $scraper
     * @return array{
     *     refunds: list<int>
     * }
     */
    private function scrapeRefunds(Crawler $scraper): array
    {
        $response = ['refunds' => []];

        foreach (range(1, 2) as $row) {
            foreach (range(1, 3) as $column) {
                $format = '%s/div[2]/div[%d]/div[2]/div[1]/div[2]/div[1]/table/tbody/tr/td/div/div[%d]/span[%d]';
                $xpath = sprintf($format, $this->baseXPath, $this->baseLevel + 6, $row, $column);
                $entryNumber = Converter::toInt(Filter::byXPath($scraper, $xpath));

                if (!in_array($entryNumber, range(1, 6), true)) {
                    continue;
                }

                $response['refunds'][] = $entryNumber;
            }
        }

        return $response;
    }
}
