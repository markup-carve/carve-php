<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Alphabetic suffix of a numbered panel reference.
 *
 * @internal
 */
final class PanelLetter
{
    public static function of(int $index): string
    {
        $out = '';
        while ($index > 0) {
            $index--;
            $out = chr(97 + $index % 26) . $out;
            $index = intdiv($index, 26);
        }

        return $out;
    }
}
