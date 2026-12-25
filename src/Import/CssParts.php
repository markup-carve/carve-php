<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The pieces of a `style` between its semicolons. Semicolons inside parentheses and quoted strings stay in a piece.
 *
 * @internal
 */
final class CssParts
{
    /**
     * @var list<\MarkupCarve\Carve\Import\CssPart>
     */
    public readonly array $all;

    /**
     * C2-M-102, C2-M-122: a semicolon in a comment outside quotes and parentheses ends no piece either.
     */
    public function __construct(string $style)
    {
        $parts = [];
        $start = 0;
        $from = 0;
        $bare = '';
        $runs = [];
        $depth = 0;
        $length = strlen($style);
        for ($at = strcspn($style, '"\'();/'); $at < $length; $at += strcspn($style, '"\'();/', $at)) {
            $char = $style[$at];
            if ($char === '"' || $char === "'") {
                $at = $this->quoteEnd($style, $at);

                continue;
            }
            if ($char === '/' && $depth === 0 && ($style[$at + 1] ?? '') === '*') {
                $before = substr($style, $from, $at - $from);
                $bare .= $before;
                $end = strpos($style, '*/', $at + 2);
                $from = $end === false ? $length : $end + 2;
                $runs[] = $before;
                $runs[] = substr($style, $at, $from - $at);
                $at = $from;

                continue;
            }
            if ($char === ';' && $depth === 0) {
                $last = substr($style, $from, $at - $from);
                $runs[] = $last;
                $parts[] = new CssPart(substr($style, $start, $at - $start), $bare . $last, $runs);
                $start = $from = $at + 1;
                $bare = '';
                $runs = [];
            }
            $depth = match ($char) {
                '(' => $depth + 1,
                ')' => max(0, $depth - 1),
                default => $depth,
            };
            $at++;
        }
        $last = substr($style, $from);
        $runs[] = $last;
        $parts[] = new CssPart(substr($style, $start), $bare . $last, $runs);

        $this->all = $parts;
    }

    /**
     * The offset behind the string that opens at `$at`, or the end of an unclosed one.
     */
    private function quoteEnd(string $style, int $at): int
    {
        $quote = $style[$at++];
        $length = strlen($style);
        while ($at < $length) {
            $at += strcspn($style, $quote . '\\', $at);
            if (($style[$at] ?? '') !== '\\') {
                return min($length, $at + 1);
            }
            $at += 2;
        }

        return $length;
    }
}
