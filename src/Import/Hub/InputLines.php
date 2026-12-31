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
     * The byte offset each line starts at.
     *
     * @return array<int>
     */
    public function starts(string $input): array
    {
        preg_match_all('/\r\n?|\n/', $input, $breaks, PREG_OFFSET_CAPTURE);
        $starts = [0];
        foreach ($breaks[0] as [$break, $at]) {
            $starts[] = $at + strlen($break);
        }

        return $starts;
    }
}
