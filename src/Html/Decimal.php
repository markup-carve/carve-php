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
     * C2-H-152: a column width times 100, rounded to the fewest digits that divided by 100 give the width again.
     */
    public static function percent(float $width): string
    {
        $percent = $width * 100;
        // Decimals of 15 digits lie so far apart that the nearest is the only one that can read back, so it stands for
        // every shorter one too. Below PHP_FLOAT_MIN a float holds fewer digits.
        for ($digits = $width < PHP_FLOAT_MIN ? 1 : 15; $digits <= 15; $digits++) {
            $text = sprintf('%.*H', $digits, $percent);
            if ((float)$text / 100 === $width) {
                return self::plain($text);
            }
        }
        $candidate = self::ofSixteenDigits($percent);

        return self::of($candidate / 100 === $width ? $candidate : $percent);
    }

    /**
     * A positive float rounded to 16 digits, a tie upwards as JavaScript's toPrecision() does; sprintf() rounds it to even.
     */
    private static function ofSixteenDigits(float $value): float
    {
        $rounded = sprintf('%.15E', $value);
        $exact = sprintf('%.50E', $value);
        if ($exact[17] >= '5' && $rounded[16] === $exact[16]) {
            // Only a tie above an even digit was rounded down, so one more needs no carry.
            $rounded[16] = (string)((int)$exact[16] + 1);
        }

        return (float)$rounded;
    }

    public static function of(float $value): string
    {
        // The precision -1 gives the shortest digits that read back, whatever the ini setting `serialize_precision` is.
        return self::plain(sprintf('%.*H', -1, $value));
    }

    /**
     * The text of a float without its exponent and closing zeros.
     */
    private static function plain(string $raw): string
    {
        $at = strpos($raw, 'E');
        if ($at === false) {
            return str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
        }
        $mantissa = substr($raw, 0, $at);
        $exponent = substr($raw, $at + 1);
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
