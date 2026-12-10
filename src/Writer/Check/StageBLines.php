<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088, C2-W-125 Stage B: lines of a paragraph that opened another block in the bare parse, a port of carve-js
 * write-check-stageb.ts `repairOpenedLine` to `escapeAttributeLines`.
 *
 * @internal
 */
final class StageBLines
{
    /**
     * Places the escapes the opened lines asked for. They wait for the line openers of the round, which a repair
     * placed on the same text first would keep from the line.
     */
    public static function placeOpenedLineEscapes(Check $c): void
    {
        foreach ($c->openedLines as [$escape, $construct]) {
            if ($c->compare()->escapeAt($escape->node, $escape->at) && $construct) {
                Check::add($c->constructs, $c->last());
            }
        }
        $c->openedLines = [];
    }
}
