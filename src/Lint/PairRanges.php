<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * The pair ranges of the bare-pair rules (carve-js `lint/structure.ts`), shared with the writer, which loads this
 * class without the rest of lint.
 *
 * @internal
 */
final class PairRanges
{
    /**
     * C2-W-147 names the vertical tab itself. PCRE's vertical whitespace class includes line separators too.
     *
     * @var string
     */
    private const SPACE = '[\p{Zs}\t\n\r\f\x0B]';

    /**
     * @var string
     */
    private const EDGE = '/^' . self::SPACE . '|' . self::SPACE . '$/u';

    /**
     * A comparison or arrow operator's equals sign cannot delimit a legacy highlight pair.
     */
    public static function eligibleHighlight(string $text, int $at): bool
    {
        return !in_array($at > 0 ? $text[$at - 1] : '', ['<', '>', '=', '!'], true)
            && !in_array($text[$at + 1] ?? '', ['<', '>', '=', '!'], true);
    }

    /**
     * The pairs of `$mark` that the rule `$id` reports in the source `$text` of one text node, as byte ranges. The
     * writer tests its own text with them (C2-W-146).
     *
     * @param string $text
     * @param string $mark
     * @param string $id
     * @param int $work
     * @param string $before The preceding inline node's last written character.
     * @param string $after The following inline node's first written character.
     *
     * @return array<array{0: int, 1: int}>
     */
    public static function find(string $text, string $mark, string $id, int &$work = 0, string $before = '', string $after = ''): array
    {
        if (isset(Position::PAIR_RULES[$id])) {
            if ($id === 'deprecated-bare-highlight' && ($before !== '' || $after !== '')) {
                $prior = $before === Position::PAIR_EDGE ? Position::PAIR_STAND_IN : $before;
                $later = $after === Position::PAIR_EDGE ? Position::PAIR_STAND_IN : $after;
                $shift = strlen($prior);
                $ranges = [];
                foreach (self::readPairs($prior . $text . $later, $mark, $id) as [$start, $end]) {
                    if ($start >= $shift && $end <= $shift + strlen($text)) {
                        $ranges[] = [$start - $shift, $end - $shift];
                    }
                }

                return $ranges;
            }

            return self::readPairs($text, $mark, $id);
        }
        // The Djot pairs, as their rule rows take them: left to right, each opener with the next closer.
        $work = 0;
        $ranges = [];
        $length = strlen($text);
        // Counts the source bytes searched for the next Djot pair mark.
        $findMark = static function (int $from) use ($text, $mark, $length, &$work): int|false {
            $found = strpos($text, $mark, $from);
            $work += ($found === false ? $length : $found + 1) - $from;

            return $found;
        };
        for ($at = 0; ($start = $findMark($at)) !== false;) {
            $end = $start + 2 <= $length ? $findMark($start + 2) : false;
            while ($end !== false && (self::endsWith($text, $end, '[\p{Zs}\t\n\r]') || self::escapedAt($text, $end))) {
                $end = $findMark($end + 1);
            }
            if ($end === false) {
                break;
            }
            if (self::djotReported($text, $mark, $start, $end)) {
                $ranges[] = [$start, $end + 1];
            }
            $at = $end + 1;
        }

        return $ranges;
    }

    /**
     * The conditions of the Djot pair rows on the pair from `$start` to the closer at `$end`.
     *
     * @param string $text
     * @param string $mark
     * @param int $start
     * @param int $end
     *
     * @return bool
     */
    private static function djotReported(string $text, string $mark, int $start, int $end): bool
    {
        $inside = substr($text, $start + 1, $end - $start - 1);
        if (
            self::escapedAt($text, $start) || preg_match(self::EDGE, $inside) === 1
            || $inside[0] === $mark || $inside[strlen($inside) - 1] === $mark
        ) {
            return false;
        }
        if ($mark === '_') {
            return !self::endsWith($text, $start, '[\p{L}\p{N}]') && !self::startsWith($text, $end + 1, '[\p{L}\p{N}]');
        }
        $before = $start > 0 ? $text[$start - 1] : '';

        return $before !== '{' && $before !== $mark && ($text[$end + 1] ?? '') !== '}';
    }

    private static function canOpen(string $text, string $mark, string $id, int $at): bool
    {
        if ($id === 'deprecated-bare-highlight' && !self::eligibleHighlight($text, $at)) {
            return false;
        }
        if (!str_starts_with($id, 'deprecated-bare-')) {
            return true;
        }

        return !self::joined($text, $at + strlen($mark), $id) && self::allowsOpener($text, $mark, $at);
    }

    /**
     * C2-W-147 strict opener neighbors, shared with the data rule scan.
     */
    public static function allowsOpener(string $text, string $mark, int $at): bool
    {
        $after = $at + strlen($mark);

        return !self::escapedAt($text, $at)
            && !($at > 0 && $text[$at - 1] === $mark[0])
            && $after < strlen($text)
            && !self::startsWith($text, $after, self::SPACE)
            && $text[$after] !== $mark[0]
            && (strlen($mark) === 2 || !self::endsWith($text, $at, '[\p{L}\p{N}]'));
    }

    /**
     * Whether `/CLASS$/u` matches `substr($text, 0, $at)`, read on the last character only: the whole prefix made
     * each test linear, and the pair search quadratic. `\z`, not `$`: PCRE `$` also matches before a final line feed.
     *
     * @param string $text
     * @param int $at
     * @param string $class
     *
     * @return bool
     */
    private static function endsWith(string $text, int $at, string $class): bool
    {
        if ($at === 0) {
            return false;
        }
        $from = $at - 1;
        while ($from > 0 && $at - $from < 4 && (ord($text[$from]) & 0xC0) === 0x80) {
            $from--;
        }

        return preg_match('/' . $class . '\z/u', substr($text, $from, $at - $from)) === 1;
    }

    /**
     * Whether `/^CLASS/u` matches `substr($text, $at)`, read on the character at `$at` only.
     *
     * @param string $text
     * @param int $at
     * @param string $class
     *
     * @return bool
     */
    private static function startsWith(string $text, int $at, string $class): bool
    {
        if ($at >= strlen($text)) {
            return false;
        }
        $lead = ord($text[$at]);
        $length = $lead < 0xC0 ? 1 : ($lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4));

        return preg_match('/^' . $class . '/u', substr($text, $at, $length)) === 1;
    }

    /**
     * The pair rules whose reading follows carve-js `paired`: a candidate opener, the first later closer that no
     * whitespace and no backslash stands before, and the test of the pair; the search goes on behind that closer.
     *
     * @param string $text
     * @param string $mark
     * @param string $id
     *
     * @return array<array{0: int, 1: int}>
     */
    private static function readPairs(string $text, string $mark, string $id): array
    {
        $ranges = [];
        $size = strlen($mark);
        $at = 0;
        $length = strlen($text);
        while ($at < $length) {
            $start = strpos($text, $mark, $at);
            if ($start === false) {
                break;
            }
            if (!self::canOpen($text, $mark, $id, $start)) {
                $at = $start + $size;

                continue;
            }
            $end = self::nextCloser($text, $mark, $id, $start + $size + 1);
            if ($end < 0) {
                break;
            }
            if (self::validPair($text, $mark, $id, $start, $end)) {
                $ranges[] = [$start, $end + $size];
            }
            $at = $end + $size;
        }

        return $ranges;
    }

    private static function nextCloser(string $text, string $mark, string $id, int $from): int
    {
        $end = $from <= strlen($text) ? strpos($text, $mark, $from) : false;
        $size = strlen($mark);
        while (
            $end !== false && (
                self::endsWith($text, $end, '[\p{Zs}\t\n\r]') || self::escapedAt($text, $end)
                || self::joined($text, $end + $size, $id)
                || ($id === 'deprecated-bare-highlight' && !self::eligibleHighlight($text, $end))
            )
        ) {
            $next = $end + $size;
            $end = $next <= strlen($text) ? strpos($text, $mark, $next) : false;
        }

        return $end === false ? -1 : $end;
    }

    private static function escapedAt(string $text, int $at): bool
    {
        $slashes = 0;
        while ($at - 1 - $slashes >= 0 && $text[$at - 1 - $slashes] === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    private static function validPair(string $text, string $mark, string $id, int $start, int $end): bool
    {
        $inside = substr($text, $start + strlen($mark), $end - $start - strlen($mark));
        if (self::escapedAt($text, $start) || $inside === '' || preg_match(self::EDGE, $inside) === 1) {
            return false;
        }
        if ($inside[0] === $mark[0] || $inside[strlen($inside) - 1] === $mark[0]) {
            return false;
        }
        if ($mark === '**' && str_contains($inside, '*')) {
            return false;
        }
        if ($id === 'markdown-strong-double-star' || $id === 'markdown-strikethrough-double-tilde') {
            return true;
        }

        return !self::endsWith($text, $start, '[\p{L}\p{N}]') && !self::startsWith($text, $end + strlen($mark), '[\p{L}\p{N}]');
    }

    /**
     * @param string $text
     * @param int $at
     * @param string $id
     *
     * @return bool
     */
    private static function joined(string $text, int $at, string $id): bool
    {
        return str_starts_with($id, 'deprecated-bare-') && self::joinedAt($text, $at);
    }

    public static function joinedAt(string $text, int $at): bool
    {
        return self::startsWith($text, $at, '[\p{M}\x{200D}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]');
    }
}
