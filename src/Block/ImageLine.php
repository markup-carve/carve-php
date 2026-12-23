<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\ImageNotePasses;
use MarkupCarve\Carve\Inline\InlineContext;

/**
 * C2-B-197: the block image line. Its shape is that of the inline image form on one line: the alt closes
 * where the bracket stack of the inline scan closes it, behind the atoms of the line (C2-I-005), and the
 * label and the tail follow the inline clauses (C2-I-066 to C2-I-079). Mirrors carve-js `image-line.ts`.
 *
 * @internal
 */
final class ImageLine
{
    private const NONE = -1;

    /**
     * @param string $s
     * @param int $end
     */
    private function __construct(private string $s, private int $end)
    {
    }

    /**
     * C2-B-197: exactly one image form, `![alt](destination)` or `![alt][label]`, with glued attribute blocks.
     *
     * @param string $s
     * @param int $pos
     * @param int $end
     *
     * @return bool
     */
    public static function isImageOnly(string $s, int $pos, int $end): bool
    {
        if ($pos + 1 >= $end || $s[$pos] !== '!' || $s[$pos + 1] !== '[') {
            return false;
        }
        $line = new self($s, $end);
        // A plain alt ends at its first closing bracket. Only the inline scan can pair brackets across atoms.
        $at = $pos + 2;
        $at += strcspn($s, '\\`<{[]', $at, $end - $at);
        $close = $at >= $end ? self::NONE : ($s[$at] === ']' ? $at : $line->formedClose($pos));
        if ($close === self::NONE || $close + 1 >= $end) {
            return false;
        }
        $p = match ($s[$close + 1]) {
            '(' => self::linkTailEnd($s, $close + 1, $end),
            '[' => $line->imageLabelEnd($pos + 2, $close),
            default => self::NONE,
        };
        if ($p < 0) {
            return false;
        }
        if ($p < $end && $s[$p] === '{') {
            $blocks = AttributeParser::readRun($s, $p, $end, new Attrs());
            if ($blocks < 0) {
                return false;
            }
            $p = $blocks;
        }

        return LineShapes::trimEnd($s, $p, $end) === $p;
    }

    /**
     * The offset of the `]` of the image that the inline scan forms at `$pos` on the line, or NONE.
     */
    private function formedClose(int $pos): int
    {
        $content = new Content($this->s, [$pos, $this->end]);
        [$scanner] = (new ImageNotePasses($content, new InlineContext(), 0, 0))->scan();
        $close = $scanner->formed[0] ?? null;

        return $close === null ? self::NONE : $content->src($close);
    }

    /**
     * C2-I-023: a line comment starts at `$p`, after whitespace or a no-break space.
     *
     * @param int $p
     *
     * @return bool
     */
    private function isLineComment(int $p): bool
    {
        $s = $this->s;
        if ($p + 1 >= $this->end || $s[$p] !== '%' || $s[$p + 1] !== '%') {
            return false;
        }
        $before = $s[$p - 1];

        return $before === ' ' || $before === "\t" || ($before === "\xA0" && $p >= 2 && $s[$p - 2] === "\xC2");
    }

    /**
     * C2-I-076, C2-I-077: the offset of the `]` that ends the image's own label, whose `[` is at `$p`, or NONE.
     *
     * @param int $p
     *
     * @return int
     */
    private function labelClose(int $p): int
    {
        $at = $p + 1;
        while ($at < $this->end && $this->s[$at] !== ']') {
            if ($this->isLineComment($at)) {
                return self::NONE;
            }
            $at += $this->s[$at] === '\\' ? 2 : 1;
        }

        return $at < $this->end ? $at : self::NONE;
    }

    /**
     * C2-I-079: a label of only spaces, tabs and line breaks has no key.
     *
     * @param string $s
     * @param int $start
     * @param int $end
     *
     * @return bool
     */
    private static function isBlank(string $s, int $start, int $end): bool
    {
        return strspn($s, " \t\n", $start, $end - $start) === $end - $start;
    }

    /**
     * C2-I-066 to C2-I-069: the offset behind the link tail whose `(` is at `$pos`, or -1. The destination
     * runs to whitespace with its parentheses balanced or escaped, and a title stands after exactly one space.
     *
     * @param string $s
     * @param int $pos
     * @param int $end
     *
     * @return int
     */
    private static function linkTailEnd(string $s, int $pos, int $end): int
    {
        $depth = 0;
        for ($p = $pos + 1; $p < $end; $p++) {
            $ch = $s[$p];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n") {
                break;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth-- === 0) {
                return $p + 1;
            } elseif ($ch === '\\' && $p + 1 < $end && ($s[$p + 1] === '(' || $s[$p + 1] === ')' || $s[$p + 1] === '\\')) {
                // C2-I-013: a destination reads only the escaped parenthesis and the escaped backslash.
                $p++;
            }
        }
        if ($depth !== 0 || $p >= $end || $s[$p] !== ' ' || $p + 1 >= $end) {
            return -1;
        }
        // C2-I-068: a quoted title, spaces and `)`; a tab is no space (C2-I-069).
        $quote = $s[$p + 1];
        if ($quote !== '"' && $quote !== "'") {
            return -1;
        }
        for ($q = $p + 2; $q < $end; $q++) {
            if ($s[$q] === '\\') {
                $q++;
            } elseif ($s[$q] === $quote) {
                $q++;
                $q += strspn($s, ' ', $q, $end - $q);

                return $q < $end && $s[$q] === ')' ? $q + 1 : -1;
            }
        }

        return -1;
    }

    /**
     * C2-I-072, C2-I-076 to C2-I-079: the offset behind the label of the image whose alt closes at `$close`.
     *
     * @param int $altStart
     * @param int $close
     *
     * @return int
     */
    private function imageLabelEnd(int $altStart, int $close): int
    {
        $s = $this->s;
        $first = $close + 2 < $this->end ? $s[$close + 2] : '';
        // C2-I-078: a label that starts with an at-sign or a caret is no reference label.
        if ($first === '@' || $first === '^') {
            return -1;
        }
        $end = $this->labelClose($close + 1);
        if ($end === self::NONE) {
            return -1;
        }
        // C2-I-072: a collapsed reference takes its key from the alt, which must not fold to nothing.
        $blank = $end === $close + 2 ? self::isBlank($s, $altStart, $close) : self::isBlank($s, $close + 2, $end);

        return $blank ? -1 : $end + 1;
    }
}
