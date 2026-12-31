<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * A CSS number as JavaScript writes the shortest decimal of a double, without an exponent (C2-H-057).
 *
 * @internal
 */
final class Decimal
{
    /**
     * A decimal this short is far from the next double, so no shorter one reads back as the same width.
     *
     * @var int
     */
    private const EXACT_LENGTH = 14;

    /**
     * C2-H-152: a column width times 100, rounded to the fewest digits that divided by 100 give the width again.
     */
    public static function percent(float $width): string
    {
        $percent = $width * 100;
        $text = self::of($percent);
        if (strlen($text) <= self::EXACT_LENGTH && (float)$text / 100 === $width) {
            return $text;
        }
        for ($digits = 1; $digits < 17; $digits++) {
            $candidate = (float)sprintf('%.' . $digits . 'H', $percent);
            if ($candidate / 100 === $width) {
                return self::of($candidate);
            }
        }

        return $text;
    }

    public static function of(float $value): string
    {
        // The precision -1 gives the shortest digits that read back, whatever the ini setting `serialize_precision` is.
        $raw = sprintf('%.*H', -1, $value);
        $parts = preg_split('/[eE]/', $raw);
        if ($parts === false || count($parts) === 1) {
            return str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
        }
        [$mantissa, $exponent] = $parts;
        $negative = str_starts_with($mantissa, '-');
        $unsigned = $negative ? substr($mantissa, 1) : $mantissa;
        $dot = strpos($unsigned, '.');
        $place = ($dot === false ? strlen($unsigned) : $dot) + (int)$exponent;
        $digits = str_replace('.', '', $unsigned);
        if ($place <= 0) {
            $decimal = '0.' . str_repeat('0', -$place) . $digits;
        } elseif ($place >= strlen($digits)) {
            $decimal = $digits . str_repeat('0', $place - strlen($digits));
        } else {
            $decimal = substr($digits, 0, $place) . '.' . substr($digits, $place);
        }

        return ($negative ? '-' : '') . (str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal);
    }
}
