<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * Text and limits every export shares: bidi controls stripped, nesting depth, the derived-text budget (C2-H-201).
 *
 * @internal
 */
final class ExportText
{
    /**
     * The bound of a recursive walk, above the parser's own nesting limit, for supplied trees.
     *
     * @var int
     */
    public const MAX_DEPTH = 1000;

    /**
     * @var int
     */
    public const DERIVED_TEXT_BYTES = 1000000;

    /**
     * Bidirectional controls the exports never write (U+202A to U+202E, U+2066 to U+2069).
     *
     * @param string $text
     *
     * @return string
     */
    public static function stripBidi(string $text): string
    {
        return (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }
}
