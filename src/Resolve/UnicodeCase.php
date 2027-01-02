<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Generated\CharacterTables;

/**
 * C2-I-127: the case mappings of Unicode 18.0.0, whatever version the host's mbstring has.
 *
 * @internal
 */
final class UnicodeCase
{
    public function lower(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), CharacterTables::LOWER);
    }

    /**
     * C2-N-098: the lower case and then the upper case, which is equal for `ẞ`, `ß` and `ss`.
     */
    public function key(string $text): string
    {
        return strtr(mb_strtoupper($this->lower($text), 'UTF-8'), CharacterTables::UPPER);
    }
}
