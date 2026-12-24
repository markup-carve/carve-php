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
     * Each piece as written, and without its comments.
     *
     * @var array<array{0: string, 1: string}>
     */
    public readonly array $all;

    /**
     * C2-M-122: a semicolon in a comment outside quotes and parentheses ends no piece either.
     */
    public function __construct(string $style)
    {
        $parts = [];
        $start = 0;
        $from = 0;
        $bare = '';
        $depth = 0;
        $length = strlen($style);
        for ($at = strcspn($style, '"\'();/'); $at < $length; $at += strcspn($style, '"\'();/', $at)) {
            $char = $style[$at];
            if ($char === '"' || $char === "'") {
                $at = $this->quoteEnd($style, $at);

                continue;
            }
            if ($char === '/' && $depth === 0 && ($style[$at + 1] ?? '') === '*') {
                $bare .= substr($style, $from, $at - $from);
                $end = strpos($style, '*/', $at + 2);
                $at = $end === false ? $length : $end + 2;
                $from = $at;

                continue;
            }
            if ($char === ';' && $depth === 0) {
                $parts[] = [substr($style, $start, $at - $start), $bare . substr($style, $from, $at - $from)];
                $start = $from = $at + 1;
                $bare = '';
            }
            $depth = match ($char) {
                '(' => $depth + 1,
                ')' => max(0, $depth - 1),
                default => $depth,
            };
            $at++;
        }
        $parts[] = [substr($style, $start), $bare . substr($style, $from)];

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
