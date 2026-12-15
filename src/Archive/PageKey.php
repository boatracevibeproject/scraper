<?php

declare(strict_types=1);

namespace BVP\Scraper\Archive;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Identifies one boatrace.jp page: a date, a page kind and, for race pages,
 * the stadium and race number.
 *
 * @author shimomo
 */
final readonly class PageKey
{
    /**
     * @param \Carbon\CarbonInterface $date
     * @param \BVP\Scraper\Archive\Page $page
     * @param int<1, 24>|null $stadiumNumber
     * @param int<1, 12>|null $raceNumber
     */
    private function __construct(
        public CarbonInterface $date,
        public Page $page,
        public ?int $stadiumNumber,
        public ?int $raceNumber,
    ) {
        //
    }

    /**
     * @param \Carbon\CarbonInterface $date
     * @return self
     */
    public static function forStadiumIndex(CarbonInterface $date): self
    {
        return new self($date->toImmutable(), Page::Index, null, null);
    }

    /**
     * @param \Carbon\CarbonInterface $date
     * @param \BVP\Scraper\Archive\Page $page
     * @param int<1, 24> $stadiumNumber
     * @param int<1, 12> $raceNumber
     * @return self
     * @throws \InvalidArgumentException
     */
    public static function forRace(CarbonInterface $date, Page $page, int $stadiumNumber, int $raceNumber): self
    {
        if ($page === Page::Index) {
            throw new InvalidArgumentException('The index page is not a race page.');
        }

        return new self($date->toImmutable(), $page, $stadiumNumber, $raceNumber);
    }

    /**
     * @param string $baseUrl
     * @return string
     */
    public function url(string $baseUrl): string
    {
        if ($this->stadiumNumber === null || $this->raceNumber === null) {
            return sprintf('%s/owpc/pc/race/index?hd=%s', $baseUrl, $this->date->format('Ymd'));
        }

        return sprintf(
            '%s/owpc/pc/race/%s?hd=%s&jcd=%02d&rno=%d',
            $baseUrl,
            $this->page->value,
            $this->date->format('Ymd'),
            $this->stadiumNumber,
            $this->raceNumber,
        );
    }

    /**
     * @return string
     */
    public function describe(): string
    {
        $date = $this->date->format('Y-m-d');

        if ($this->stadiumNumber === null || $this->raceNumber === null) {
            return sprintf('%s %s', $date, $this->page->value);
        }

        return sprintf('%s stadium %d race %d %s', $date, $this->stadiumNumber, $this->raceNumber, $this->page->value);
    }

    /**
     * @return array{date: non-empty-string, page: non-empty-string, stadium_number: ?int, race_number: ?int}
     */
    public function toContext(): array
    {
        /** @var non-empty-string $date */
        $date = $this->date->format('Y-m-d');

        return [
            'date' => $date,
            'page' => $this->page->value,
            'stadium_number' => $this->stadiumNumber,
            'race_number' => $this->raceNumber,
        ];
    }
}
