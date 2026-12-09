<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;

/**
 * Pipe tables (C2-B-166 to C2-B-187) and delimited tables (C2-B-180, C2-B-181, C2-B-209).
 * Rows are recorded on the table frame while the lines are read; the nodes are made at close,
 * when the head, the spans and the footer are known (C2-B-191).
 *
 * @internal
 */
final class TableBuilder
{
    use TableBuilderRows;
    use TableBuilderBodies;

    /**
     * Splits a table row (C2-B-166, C2-B-167, C2-B-169). Returns the separator offsets up to the
     * closing pipe, the row end and the row attributes, or null when the line is no row.
     *
     * @param string $s
     * @param int $j Offset of the first pipe or of the `+` of a continuation row.
     * @param int $le
     *
     * @return array{seps: array<int>, end: int, attrs: \MarkupCarve\Carve\Attrs|null, comment: int|null}|null
     */
    public static function split(string $s, int $j, int $le): ?array
    {
        $end = LineShapes::trimEnd($s, $j, $le);
        $seps = [];
        $k = $j + 1;
        while ($k < $end) {
            $k += strcspn($s, '|\\`', $k, $end - $k);
            if ($k >= $end) {
                break;
            }
            $ch = $s[$k];
            if ($ch === '\\') {
                $k += 2;

                continue;
            }
            if ($ch === '`') {
                $run = strspn($s, '`', $k, $end - $k);
                $close = self::findRun($s, $k + $run, $end, $run);
                $k = $close < 0 ? $k + $run : $close + $run;

                continue;
            }
            // Only a pipe before `{` or ` {` can carry row attributes; tail() reads them.
            $b = $k + 1 < $end ? $s[$k + 1] : '';
            if ($b === '{' || $b === ' ' && $k + 2 < $end && $s[$k + 2] === '{') {
                $rowAttrs = null;
                $afterAttrs = self::tail($s, $k, $end, $rowAttrs);
                if ($afterAttrs >= 0 && $rowAttrs !== null) {
                    $seps[] = $k;
                    $k = $afterAttrs;

                    continue;
                }
            }
            $seps[] = $k;
            $k++;
        }
        // C2-B-166: the last separator is the closing pipe; only a row attribute and a line comment follow it.
        $n = count($seps) - 1;
        if ($n < 0) {
            return null;
        }
        $attrs = null;
        $rowEnd = self::tail($s, $seps[$n], $end, $attrs);

        $commentAt = $rowEnd >= 0 && $rowEnd < $end
            ? $rowEnd + strspn($s, " \t", $rowEnd, $end - $rowEnd)
            : null;
        // C2-B-166: a pipe in a trailing comment is still later than the proposed closing pipe.
        if ($commentAt !== null && strcspn($s, '|', $commentAt, $end - $commentAt) < $end - $commentAt) {
            return null;
        }

        return $rowEnd < 0 ? null : [
            'seps' => $seps,
            'end' => $commentAt === null ? $le : $rowEnd,
            'attrs' => $attrs,
            'comment' => $commentAt,
        ];
    }

    /**
     * After the closing pipe: a row attribute glued or after one space, then a line comment.
     * Returns the end of the row without the comment, or -1.
     *
     * @param string $s
     * @param int $p
     * @param int $end
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return int
     */
    private static function tail(string $s, int $p, int $end, ?Attrs &$attrs): int
    {
        $k = $p + 1;
        $rowEnd = $k;
        $b = $k < $end && $s[$k] === '{' ? $k : ($k + 1 < $end && $s[$k] === ' ' && $s[$k + 1] === '{' ? $k + 1 : -1);
        if ($b >= 0) {
            $a = new Attrs();
            while ($b < $end && $s[$b] === '{') {
                $next = AttributeParser::read($s, $b, $end, $a);
                if ($next < 0 || AttributeParser::$lastEmpty) {
                    return -1;
                }
                $k = $next;
                $b = $next;
            }
            $attrs = $a;
            $rowEnd = $k;
        }
        if ($k === $end) {
            return $rowEnd;
        }
        // C2-B-133, C2-B-167: `%%` after whitespace starts a line comment, also as the head of a longer run.
        $ws = strspn($s, " \t", $k, $end - $k);
        if ($ws > 0 && strspn($s, '%', $k + $ws, $end - $k - $ws) >= 2) {
            return $rowEnd;
        }

        return -1;
    }

    /**
     * @param string $s
     * @param int $k
     * @param int $le
     * @param int $run
     *
     * @return int
     */
    private static function findRun(string $s, int $k, int $le, int $run): int
    {
        while ($k < $le) {
            $p = strpos($s, '`', $k);
            if ($p === false || $p >= $le) {
                return -1;
            }
            $n = strspn($s, '`', $p, $le - $p);
            if ($n === $run) {
                return $p;
            }
            $k = $p + $n;
        }

        return -1;
    }

    /**
     * Reads the cells of a split row (C2-B-171, C2-B-172, C2-B-182).
     *
     * @param string $s
     * @param int $j
     * @param array<int> $seps
     *
     * @return array<\MarkupCarve\Carve\Block\TableCell>
     */
    public static function cells(string $s, int $j, array $seps): array
    {
        $cells = [];
        $start = $j + 1;
        foreach ($seps as $sep) {
            $cells[] = self::cell($s, $start, $sep);
            $start = $sep + 1;
        }

        return $cells;
    }

    /**
     * @param string $s
     * @param int $start
     * @param int $end
     *
     * @return \MarkupCarve\Carve\Block\TableCell
     */
    private static function cell(string $s, int $start, int $end): TableCell
    {
        $cell = new TableCell($start, $end);
        $k = $start;
        if ($k < $end && $s[$k] === '=' && ($k + 1 === $end || str_contains(" \t{<>?~", $s[$k + 1]))) {
            $cell->header = true;
            $k++;
        }
        $first = true;
        while ($k < $end && $s[$k] === '{') {
            $next = self::cellBrace($s, $k, $end, $cell, $first);
            if ($next === $k) {
                break;
            }
            $k = $next;
            $first = false;
        }
        $k += strspn($s, " \t", $k, $end - $k);
        $ce = $end;
        while ($ce > $k && ($s[$ce - 1] === ' ' || $s[$ce - 1] === "\t")) {
            $ce--;
        }
        $cell->cs = $k;
        $cell->ce = $ce;
        if ($ce - $k === 1 && ($s[$k] === '<' || $s[$k] === '^')) {
            $cell->mark = $s[$k];
        }

        return $cell;
    }

    /**
     * C2-B-187, C2-B-210: a count attribute: one or more digits, empty counts as 1, else null.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string $key
     *
     * @return int|null
     */
    public static function count(?Attrs $attrs, string $key): ?int
    {
        $v = $attrs?->exact($key);
        if ($v === null) {
            return null;
        }
        if ($v === '') {
            return 1;
        }

        return ctype_digit($v) ? (int)$v : null;
    }
}
