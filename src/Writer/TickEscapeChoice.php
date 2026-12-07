<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Compares a checked write with the earlier local tick spelling.
 *
 * @internal
 */
final class TickEscapeChoice
{
    public static function onlyAddsTickEscapes(string $earlier, string $later): bool
    {
        $i = 0;
        $j = 0;
        $added = false;
        $earlierLength = strlen($earlier);
        $laterLength = strlen($later);
        while ($i < $earlierLength && $j < $laterLength) {
            if ($later[$j] === '\\' && ($later[$j + 1] ?? '') === '`' && $earlier[$i] === '`') {
                $added = true;
                $j++;
            }
            if ($earlier[$i] !== ($later[$j] ?? null)) {
                return false;
            }
            $i++;
            $j++;
        }

        return $added && $i === $earlierLength && $j === $laterLength;
    }
}
