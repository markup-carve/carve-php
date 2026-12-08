<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Leading indentation as djot.js measures it: a tab counts one column, like a space (carve#7836).
 * The djot library's IndentationHelper counts a tab as two.
 *
 * @internal
 */
final class DjotIndent
{
    public static function width(string $line): int
    {
        return strspn($line, " \t");
    }
}
