<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-104: the direction of a straight quote from its two neighbors. The parser, the writer and the tree typography
 * call share it.
 *
 * @internal
 */
final class QuoteRule
{
    /**
     * What a quote sees where a node stands beside it: no character, no opening punctuation and not the end.
     *
     * @var int
     */
    public const NODE = 0x110000;

    /**
     * Whether the quote behind `$previous` needs its next neighbor: only a colon and an equals sign ask for it.
     */
    public static function readsNext(int $previous): bool
    {
        return isset(Atom::QUOTE_READS_NEXT[$previous]);
    }

    /**
     * Whether a quote opens.
     *
     * @param int $previous The code point before it, -1 at the start of the content or behind an opening mark.
     * @param int $next The code point behind it, -1 at the end of the content or before a closing mark or bracket,
     *     `NODE` before an opening mark, an opening bracket or an atom.
     */
    public static function opens(int $previous, int $next): bool
    {
        if (isset(Atom::QUOTE_READS_NEXT[$previous])) {
            return !Chars::isSpace($next) && !isset(Atom::QUOTE_CLOSES_BEFORE[$next]);
        }

        return Chars::isSpace($previous) || isset(Atom::QUOTE_AFTER[$previous]);
    }
}
