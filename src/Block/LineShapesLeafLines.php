<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use function count;
use function strlen;

/**
 * A cohesive part of the line shapes.
 *
 * @internal
 */
trait LineShapesLeafLines
{
    /**
     * C2-B-159: three or more stars and trailing spaces and tabs.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return bool
     */
    public static function isThematic(string $s, int $j, int $le): bool
    {
        $n = strspn($s, '*', $j, $le - $j);

        return $n >= 3 && self::trimEnd($s, $j + $n, $le) === $j + $n;
    }

    /**
     * C2-B-108, C2-B-116 to C2-B-118, C2-B-122: a backtick fence opener.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return \MarkupCarve\Carve\Block\Opener|null
     */
    public static function codeFence(string $s, int $j, int $le): ?Opener
    {
        $n = strspn($s, '`', $j, $le - $j);
        if ($n < 3) {
            return null;
        }
        $k = $j + $n;
        $end = self::trimEnd($s, $k, $le);
        if (strpos(substr($s, $k, $end - $k), '`') !== false) {
            return null;
        }
        $info = new Opener($n);
        if ($k === $end && $k < $le && $s[$k] === "\t") {
            $info->extra = $k;

            return $info;
        }
        if ($k < $end && $s[$k] === ' ') {
            $k++;
        }
        if ($k < $end && ($s[$k] === ' ' || $s[$k] === "\t")) {
            // C2-B-122: a second space or a tab behind the run leaves no language, and the rest is further words.
            $info->extra = $k + strspn($s, ' ', $k, $end - $k);

            return $info;
        }
        if ($k < $end && $s[$k] === '=') {
            // C2-B-225: the raw format ends at the first character outside its name set.
            $w = strspn($s, Tables::CHARS_RAW_FORMAT, $k + 1, $end - $k - 1);
            if ($w > 0 && ctype_alpha($s[$k + 1])) {
                // C2-B-122: a raw fence takes no title and no label.
                $info->raw = substr($s, $k + 1, $w);
                $info->wordEnd = $k + 1 + $w;

                return self::further($s, $info->wordEnd, $end, $info);
            }
        }
        $w = strspn($s, Tables::CHARS_LANGUAGE_WORD, $k, $end - $k);
        if ($w > 0) {
            $info->syntax = substr($s, $k, $w);
            $k += $w;
            $info->wordEnd = $k;
            if ($k < $end && $s[$k] !== ' ') {
                return self::further($s, $k, $end, $info);
            }
        }

        return self::further($s, self::titleAndLabel($s, $k, $end, $info, $w > 0), $end, $info);
    }

    /**
     * C2-B-014: a run of three or more backticks, colons or percent signs that opens or closes.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return bool
     */
    public static function isFenceLine(string $s, int $j, int $le): bool
    {
        $ch = $s[$j];
        if ($ch === '`') {
            return self::codeFence($s, $j, $le) !== null;
        }
        if ($ch === ':') {
            return self::div($s, $j, $le) !== null;
        }

        return $ch === '%' && strspn($s, '%', $j, $le - $j) >= 3;
    }

    /**
     * C2-B-238: `::name[label]`, optional glued attribute blocks and trailing spaces. The label's closing bracket is
     * found by raw bracket counting, where an escaped bracket or one inside a code span does not count.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return array{name: string, labelStart: int, labelEnd: int, attrsStart: int}|null
     */
    public static function leafExtension(string $s, int $j, int $le): ?array
    {
        if ($j + 2 >= $le || $s[$j] !== ':' || $s[$j + 1] !== ':') {
            return null;
        }
        $open = strpos($s, '[', $j + 2);
        if ($open === false || $open >= $le) {
            return null;
        }
        $name = substr($s, $j + 2, $open - $j - 2);
        if (!self::isLeafName($name)) {
            return null;
        }
        $close = self::leafLabelEnd($s, $open, $le);
        if ($close < 0) {
            return null;
        }
        $after = AttributeParser::readRun($s, $close + 1, $le, new Attrs(), true);
        $after = $after < 0 ? $close + 1 : $after;
        if (self::trimEnd($s, $after, $le) !== $after) {
            return null;
        }

        return ['name' => $name, 'labelStart' => $open + 1, 'labelEnd' => $close, 'attrsStart' => $close + 1];
    }

    /**
     * C2-I-094: a letter or `_`, then letters, digits, `_` and `-`, not ending with `-` or `_`.
     *
     * @param string $name
     *
     * @return bool
     */
    public static function isLeafName(string $name): bool
    {
        $n = strlen($name);

        return $n > 0 && strspn($name, Tables::SIGIL_INLINE_EXTENSION_FIRST, 0, 1) === 1
            && strspn($name, Tables::SIGIL_INLINE_EXTENSION_REST, 1) === $n - 1
            && $name[$n - 1] !== '-' && $name[$n - 1] !== '_';
    }

    /**
     * C2-B-238: an escaped bracket and a bracket inside a matched code span on the line do not count. The next few
     * runs find the usual closing run; the run index, which keeps a line with many runs linear, is built past them.
     *
     * @param string $s
     * @param int $open
     * @param int $le
     *
     * @return int
     */
    private static function leafLabelEnd(string $s, int $open, int $le): int
    {
        $depth = 1;
        $runs = null;
        $cursors = [];
        for ($at = $open + 1; $at < $le; $at++) {
            $at += strcspn($s, '\\[]`', $at, $le - $at);
            if ($at >= $le) {
                return -1;
            }
            $ch = $s[$at];
            if ($ch === '\\') {
                $at++;
            } elseif ($ch === '`') {
                $run = strspn($s, '`', $at, $le - $at);
                $close = -2;
                for ($next = $at + $run, $near = 0; $close === -2 && $near < self::NEAR_RUNS; $near++) {
                    $next += strcspn($s, '`', $next, $le - $next);
                    $length = $next < $le ? strspn($s, '`', $next, $le - $next) : 0;
                    $close = $length === 0 ? -1 : ($length === $run ? $next : -2);
                    $next += $length;
                }
                if ($close === -2) {
                    $runs ??= self::backtickRuns($s, $at + $run, $le);
                    $close = self::runCloser($runs[$run] ?? [], $cursors[$run], $at + $run);
                }
                $at = ($close < 0 ? $at + $run : $close + $run) - 1;
            } elseif ($ch === '[') {
                $depth++;
            } elseif (--$depth === 0) {
                return $at;
            }
        }

        return -1;
    }

    /**
     * The first start in `$list` at or after `$from`, or -1. Calls for one list move forward from `$cursor`.
     *
     * @param-out int $cursor
     *
     * @param array<int> $list
     * @param int|null $cursor
     * @param int $from
     *
     * @return int
     */
    private static function runCloser(array $list, ?int &$cursor, int $from): int
    {
        $index = $cursor ?? 0;
        $count = count($list);
        while ($index < $count && $list[$index] < $from) {
            $index++;
        }
        $cursor = $index;

        return $index < $count ? $list[$index] : -1;
    }

    /**
     * Start offsets of the backtick runs between `$pos` and `$le`, by run length.
     *
     * @param string $s
     * @param int $pos
     * @param int $le
     *
     * @return array<int, array<int>>
     */
    private static function backtickRuns(string $s, int $pos, int $le): array
    {
        $runs = [];
        while ($pos < $le) {
            $pos += strcspn($s, '`', $pos, $le - $pos);
            if ($pos >= $le) {
                break;
            }
            $length = strspn($s, '`', $pos, $le - $pos);
            $runs[$length][] = $pos;
            $pos += $length;
        }

        return $runs;
    }

    /**
     * C2-B-146: `^`, one or more spaces and content. Returns the content offset or -1.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return int
     */
    public static function caption(string $s, int $j, int $le): int
    {
        if ($s[$j] !== '^' || $j + 1 >= $le || $s[$j + 1] !== ' ') {
            return -1;
        }
        $k = $j + 1 + strspn($s, ' ', $j + 1, $le - $j - 1);
        $k += strspn($s, " \t", $k, $le - $k);

        return self::trimEnd($s, $k, $le) > $k ? $k : -1;
    }

    /**
     * @param string $s
     * @param int $k
     * @param int $le
     *
     * @return bool
     */
    private static function attrsThenEnd(string $s, int $k, int $le): bool
    {
        if ($k < $le && $s[$k] === '{') {
            $end = AttributeParser::readRun($s, $k, $le, new Attrs());
            if ($end < 0) {
                return false;
            }
            $k = $end;
        }

        return self::trimEnd($s, $k, $le) === $k;
    }

    /**
     * C2-B-232: a frontmatter opener that names its format. Returns the format or null.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return string|null
     */
    public static function typedFrontmatter(string $s, int $j, int $le): ?string
    {
        return self::trimEnd($s, $j + 3, $le) > $j + 3 ? self::frontmatter($s, $j, $le) : null;
    }

    /**
     * C2-B-083: the tail of a link definition from `$k` to `$end`, a title and then an attribute block, each
     * optional but not both absent; with `$title` false only the attribute block.
     *
     * @param string $s
     * @param int $k
     * @param int $end The offset after the last character that is not a space or a tab.
     * @param bool $title
     *
     * @return array{tooltip?: string, attrs?: \MarkupCarve\Carve\Attrs}|null
     */
    public static function linkDefTail(string $s, int $k, int $end, bool $title): ?array
    {
        if ($k >= $end) {
            return null;
        }
        $tail = [];
        $q = $s[$k];
        if ($title && ($q === '"' || $q === "'")) {
            $close = self::titleEnd($s, $k + 1, $end, $q);
            if ($close < 0) {
                return null;
            }
            $tooltip = self::quotedTitle($s, $k + 1, $close, $q);
            if ($tooltip === null) {
                return null;
            }
            $tail['tooltip'] = $tooltip;
            $k = $close + 1;
            if ($k === $end) {
                return $tail;
            }
            if ($s[$k] !== ' ' || $k + 1 >= $end) {
                return null;
            }
            $k++;
        }
        if ($s[$k] !== '{') {
            return null;
        }
        $attrs = new Attrs();
        $after = AttributeParser::read($s, $k, $end, $attrs, false);
        if ($after !== $end) {
            return null;
        }
        $tail['attrs'] = $attrs;

        return $tail;
    }

    private static function titleEnd(string $s, int $from, int $end, string $quote): int
    {
        for ($i = $from; $i < $end; $i++) {
            if ($s[$i] === '\\' && $i + 1 < $end && ctype_punct($s[$i + 1])) {
                $i++;
            } elseif ($s[$i] === $quote) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * C2-I-068: a title reads escapes; an unescaped quote of its kind ends it.
     *
     * @param string $s
     * @param int $k
     * @param int $end Offset of the closing quote.
     * @param string $q
     *
     * @return string|null
     */
    private static function quotedTitle(string $s, int $k, int $end, string $q): ?string
    {
        $out = '';
        while ($k < $end) {
            $n = strcspn($s, '\\' . $q, $k, $end - $k);
            $out .= substr($s, $k, $n);
            $k += $n;
            if ($k >= $end) {
                break;
            }
            if ($s[$k] === $q) {
                return null;
            }
            if ($k + 1 < $end + 1 && ctype_punct($s[$k + 1])) {
                $out .= $s[$k + 1];
                $k += 2;

                continue;
            }
            $out .= '\\';
            $k++;
        }

        return $out;
    }

    /**
     * C2-B-084: `*[label]:`, one space and a plain-text expansion.
     *
     * @param string $s
     * @param int $j
     * @param int $le
     *
     * @return array{key: string, expansion: string}|null
     */
    public static function abbreviationDef(string $s, int $j, int $le): ?array
    {
        if ($j + 2 >= $le || $s[$j + 1] !== '[') {
            return null;
        }
        $n = strspn($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', $j + 2, $le - $j - 2);
        $k = $j + 2 + $n;
        if ($n === 0 || $k + 2 >= $le || $s[$k] !== ']' || $s[$k + 1] !== ':' || $s[$k + 2] !== ' ') {
            return null;
        }
        $end = self::trimEnd($s, $k + 3, $le);
        if ($end <= $k + 3) {
            return null;
        }

        return ['key' => substr($s, $j + 2, $n), 'expansion' => substr($s, $k + 3, $end - $k - 3)];
    }
}
