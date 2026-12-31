<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The lines of an import's input, as league/commonmark splits them.
 *
 * @internal
 */
final class InputLines
{
    /**
     * The byte offset and the text, without its line break, of each of the 1-based lines `$wanted` that the input has.
     *
     * @param string $input
     * @param array<int> $wanted
     *
     * @return array<int, array{int, string}>
     */
    public function at(string $input, array $wanted): array
    {
        $wanted = array_flip($wanted);
        $left = count($wanted);
        $length = strlen($input);
        $out = [];
        for ($line = 1, $start = 0; $left > 0 && $start <= $length; $line++) {
            $size = strcspn($input, "\r\n", $start);
            if (isset($wanted[$line])) {
                $out[$line] = [$start, substr($input, $start, $size)];
                $left--;
            }
            $end = $start + $size;
            $start = $end + (substr_compare($input, "\r\n", $end, 2) === 0 ? 2 : 1);
        }

        return $out;
    }
}
