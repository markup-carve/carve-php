<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * The width of a table column as HTML writes it.
 *
 * @internal
 */
final class ColumnWidth
{
    /**
     * C2-H-152: a column width times 100, rounded to the fewest digits that divided by 100 give the width again.
     */
    public function percent(float $width): string
    {
        $percent = $width * 100;
        // Decimals of 15 digits lie so far apart that the nearest is the only one that can read back, so it stands for
        // every shorter one too. Below PHP_FLOAT_MIN a float holds fewer digits.
        for ($digits = $width < PHP_FLOAT_MIN ? 1 : 15; $digits <= 15; $digits++) {
            $text = sprintf('%.*H', $digits, $percent);
            if ((float)$text / 100 === $width) {
                return str_contains($text, 'E') ? Decimal::of((float)$text) : $text;
            }
        }
        $candidate = $this->ofSixteenDigits($percent);

        return Decimal::of($candidate / 100 === $width ? $candidate : $percent);
    }

    /**
     * A positive float rounded to 16 digits, a tie upwards as JavaScript's toPrecision() does; sprintf() rounds it to even.
     */
    private function ofSixteenDigits(float $value): float
    {
        $rounded = sprintf('%.15E', $value);
        $exact = sprintf('%.50E', $value);
        if ($exact[17] >= '5' && $rounded[16] === $exact[16]) {
            // Only a tie above an even digit was rounded down, so one more needs no carry.
            $rounded[16] = (string)((int)$exact[16] + 1);
        }

        return (float)$rounded;
    }
}
