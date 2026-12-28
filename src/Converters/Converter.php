<?php

declare(strict_types=1);

namespace BVP\Scraper\Converters;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ValueError;

/**
 * @author shimomo
 */
final class Converter
{
    /**
     * The days of boatrace.jp are Japanese days.
     *
     * @var non-empty-string
     */
    private const string TIMEZONE = 'Asia/Tokyo';

    /**
     * Reads the number at the start of the value, so that a unit behind it
     * (`1800m`) does no harm. A string that does not start with a number,
     * such as the dash or the wording a cell prints in place of one, is
     * reported as missing: casting it would give a zero that passes for a
     * real value.
     *
     * @param int|float|string|null $value
     * @return ?int
     */
    public static function toInt(int|float|string|null $value): ?int
    {
        return self::startsWithNumber($value) ? (int) $value : null;
    }

    /**
     * @param int|float|string $value
     * @return int
     */
    public static function toIntStrict(int|float|string $value): int
    {
        return (int) $value;
    }

    /**
     * @param int|float|string|null $value
     * @return int|float|string|null
     */
    public static function toIntOrReturn(int|float|string|null $value): int|float|string|null
    {
        return is_numeric($value) ? (int) $value : $value;
    }

    /**
     * See {@see self::toInt()} for what is reported as missing.
     *
     * @param int|float|string|null $value
     * @return ?float
     */
    public static function toFloat(int|float|string|null $value): ?float
    {
        return self::startsWithNumber($value) ? (float) $value : null;
    }

    /**
     * @param int|float|string $value
     * @return float
     */
    public static function toFloatStrict(int|float|string $value): float
    {
        return (float) $value;
    }

    /**
     * @param int|float|string|null $value
     * @return int|float|string|null
     */
    public static function toFloatOrReturn(int|float|string|null $value): int|float|string|null
    {
        return is_numeric($value) ? (float) $value : $value;
    }

    /**
     * @param int|float|string|null $value
     * @return ?string
     */
    public static function toString(int|float|string|null $value): ?string
    {
        return $value !== null ? (string) $value : null;
    }

    /**
     * @param int|float|string $value
     * @return string
     */
    public static function toStringStrict(int|float|string $value): string
    {
        return (string) $value;
    }

    /**
     * Reads a string on the Japanese clock whatever the default timezone of
     * the process is, because `today` in UTC is still the day before for the
     * first nine hours of a day in Japan. An instance already says which day
     * it means, in its own timezone, so it is taken as it is.
     *
     * @param \Carbon\CarbonInterface|string $value
     * @return \Carbon\CarbonImmutable
     */
    public static function toDate(CarbonInterface|string $value): CarbonImmutable
    {
        return $value instanceof CarbonInterface
            ? $value->toImmutable()
            : CarbonImmutable::parse($value, self::TIMEZONE);
    }

    /**
     * @param int|float|string|null $value
     * @return null
     */
    public static function toNull(int|float|string|null $value): null
    {
        return null;
    }

    /**
     * @param ?string $value
     * @param string $mode
     * @return ?string
     */
    public static function toKana(?string $value, string $mode = 'KVas'): ?string
    {
        return $value !== null ? mb_convert_kana($value, $mode, 'UTF-8') : null;
    }

    /**
     * Multibyte-safe trim, including the full-width space (U+3000) boatrace.jp
     * markup frequently uses. Kept as our own helper (rather than PHP 8.4's
     * mb_trim()) because this library targets php: ^8.2.
     *
     * @param ?string $value
     * @return ?string
     */
    public static function trim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $value) ?? $value;
    }

    /**
     * @param ?string $value
     * @return ?int
     */
    public static function toDayNumber(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $value = self::trim($value);
        $value = self::toKana($value);
        $value = self::toInt($value);

        return $value;
    }

    /**
     * @param string $value
     * @return string
     */
    public static function toCamelCase(string $value): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $value))));
    }

    /**
     * @template TValue
     * @param array<string, TValue> $array
     * @return array<string, TValue>
     */
    public static function toCamelCaseKeys(array $array): array
    {
        $response = [];

        foreach ($array as $key => $value) {
            $response[self::toCamelCase($key)] = $value;
        }

        return $response;
    }

    /**
     * @template T of \UnitEnum
     * @param callable(): ?T $resolver
     * @return ?T
     */
    public static function toEnumOrNull(callable $resolver): ?object
    {
        try {
            return $resolver();
        } catch (ValueError) {
            return null;
        }
    }

    /**
     * @psalm-assert-if-true !null $value
     *
     * @param int|float|string|null $value
     * @return bool
     */
    private static function startsWithNumber(int|float|string|null $value): bool
    {
        return is_string($value)
            ? preg_match('/^\s*[+-]?(?:\d|\.\d)/', $value) === 1
            : $value !== null;
    }
}
