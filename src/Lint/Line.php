<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * One source line: its text without the line ending, its byte range and what the tree says about it.
 *
 * @internal
 */
final class Line
{
    /**
     * The line projection used by the lint rules, with opaque and escaped bytes masked in place.
     */
    public ?string $masked = null;

    public function __construct(
        public string $text,
        public int $start,
        public int $end,
        public int $number,
        public string $path = '',
        public bool $opaque = false,
        public bool $paragraph = false,
        public ?int $content = null,
    ) {
    }

    /**
     * The offset behind the indentation and up to `$marks` quote marks.
     */
    public function quoteStart(int $marks = PHP_INT_MAX): int
    {
        $text = $this->text;
        $at = strspn($text, " \t");
        $length = strlen($text);
        while ($marks-- > 0 && ($text[$at] ?? '') === '>' && (($text[$at + 1] ?? '') === ' ' || $at + 1 === $length)) {
            $at++;
            if (($text[$at] ?? '') === ' ') {
                $at++;
            }
            $at += strspn($text, " \t", $at);
        }

        return $this->start + $at;
    }
}
