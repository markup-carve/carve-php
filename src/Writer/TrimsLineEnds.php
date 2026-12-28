<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-022: the blanks at the end of a line.
 *
 * @internal
 */
trait TrimsLineEnds
{
    /**
     * `$line` without the spaces and tabs at its end, before a CR too, which the line ending takes (C2-W-016), but not
     * where the CR is data: in a cell and in a snippet value.
     */
    private function trimLine(string $line, bool $keepsCr): string
    {
        $kept = rtrim($line, " \t");

        return !$keepsCr && str_ends_with($kept, "\r") ? rtrim(substr($kept, 0, -1), " \t") . "\r" : $kept;
    }
}
