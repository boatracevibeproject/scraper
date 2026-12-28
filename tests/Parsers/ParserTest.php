<?php

declare(strict_types=1);

namespace BVP\Scraper\Tests\Parsers;

use BVP\Scraper\Parsers\Parser;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class ParserTest extends TestCase
{
    /**
     * A scraper falls back on the row for an absent entry number, but leaves
     * out a row whose number is not one of a boat, so the two must differ.
     */
    public function testParseEntryNumberKeepsAnUnreadableNumberApartFromAnAbsentOne(): void
    {
        $this->assertSame(['entry_number' => 0], Parser::parseEntryNumber('-'));
        $this->assertSame(['entry_number' => null], Parser::parseEntryNumber(''));
    }

    public function testParseNameSplitsOnTheSpace(): void
    {
        $this->assertSame(['name' => '田中 太郎'], Parser::parseName('田中 太郎'));
    }

    public function testParseNameRestoresTheSpaceForAKnownUnspacedName(): void
    {
        $this->assertSame(['name' => 'マイケル 田代'], Parser::parseName('マイケル田代'));
    }

    public function testParseNameKeepsAnUnknownUnspacedName(): void
    {
        $this->assertSame(['name' => '未知野太郎'], Parser::parseName('未知野太郎'));
    }

    public function testParseNameReportsAnAbsentNameAsMissing(): void
    {
        $this->assertSame(['name' => null], Parser::parseName(null));
        $this->assertSame(['name' => null], Parser::parseName(''));
    }
}
