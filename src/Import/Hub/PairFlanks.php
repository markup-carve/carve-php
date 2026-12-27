<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The characters beside a dialect pair, which decide whether it is one.
 *
 * @internal
 */
final class PairFlanks
{
    /**
     * The character before byte `$start` and the one from byte `$end` on. A UTF-8 character has at most four bytes, so
     * a pair costs the same wherever it stands in the text.
     *
     * @param string $value
     * @param int $start
     * @param int $end
     */
    public function of(string $value, int $start, int $end): string
    {
        return mb_substr(substr($value, max(0, $start - 4), min(4, $start)), -1) . mb_substr(substr($value, $end, 4), 0, 1);
    }
}
