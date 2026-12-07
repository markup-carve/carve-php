<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;

/**
 * The platform autolink rules of carve-js `lint/structure.ts` (C2-W-109): they read the source a host scans, so a
 * token's boundaries and a bare URL around it are read there, across the edges of the nodes the parse split it into.
 *
 * @internal
 */
final class PlatformRules
{
    /**
     * @var array<string>
     */
    public const NODES = ['text', 'mention', 'tag', 'code'];

    /**
     * The `\S+` of carve-js as bytes: the ECMAScript spaces past ASCII are excluded by their UTF-8 sequences, so a
     * malformed byte, which carve-js reads as U+FFFD, stays inside the URL (C2-B-218).
     *
     * @var string
     */
    private const BARE_URL = '/\b[a-zA-Z][a-zA-Z0-9+.-]*:\/\/(?:[^\t\n\x0B\f\r \xC2\xE1\xE2\xE3\xEF]|\xC2(?!\xA0)'
        . '|\xE1(?!\x9A\x80)|\xE2(?!\x80[\x80-\x8A\xA8\xA9\xAF]|\x81\x9F)|\xE3(?!\x80\x80)|\xEF(?!\xBB\xBF))+/';

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function issue(Node $node, string $path, Context $c): void
    {
        self::tokens($node, $path, $c, '#');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function mention(Node $node, string $path, Context $c): void
    {
        self::tokens($node, $path, $c, '@');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param string $sigil
     *
     * @return void
     */
    private static function tokens(Node $node, string $path, Context $c, string $sigil): void
    {
        $type = $node->type()->value;
        if (!in_array($type, self::NODES, true)) {
            return;
        }
        $range = Support::bounds($node);
        if ($range === null) {
            return;
        }
        $source = $c->source;
        $text = substr($source, $range[0], $range[1] - $range[0]);
        $masked = $type === 'code' ? self::codeDestinations($text, $range[0]) : [];
        $length = strlen($text);
        for ($found = strpos($text, $sigil); $found !== false; $found = self::next($text, $sigil, $found + 1, $length)) {
            $at = $range[0] + $found;
            $end = self::tokenEnd($source, $at, $sigil);
            if ($end < 0 || self::inBareUrl($at, $c) || self::within($masked, $at)) {
                continue;
            }
            $c->report($sigil === '@' ? 'platform-mention-token' : 'platform-issue-reference', $at, $end, $path, [
                'host' => 'GitHub',
                'text' => substr($source, $at, $end - $at),
            ]);
            $found = $end - $range[0] - 1;
        }
    }

    /**
     * The next `$sigil` from `$from`; a token may end past the node, as `indexOf` past the end finds nothing.
     */
    private static function next(string $text, string $sigil, int $from, int $length): int|false
    {
        return $from > $length ? false : strpos($text, $sigil, $from);
    }

    private static function isAsciiWord(string $ch): bool
    {
        return $ch !== '' && (ctype_alnum($ch) || $ch === '_');
    }

    private static function at(string $source, int $at): string
    {
        return $at >= 0 && $at < strlen($source) ? $source[$at] : '';
    }

    private static function inBareUrl(int $at, Context $c): bool
    {
        $number = $c->lineOf($at);
        if (!isset($c->bareUrls[$number])) {
            $spans = [];
            $line = $c->lines[$number - 1] ?? null;
            if ($line !== null && preg_match_all(self::BARE_URL, $line->text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$match, $offset]) {
                    $spans[] = [$line->start + $offset, $line->start + $offset + strlen($match)];
                }
            }
            $c->bareUrls[$number] = $spans;
        }

        return self::within($c->bareUrls[$number], $at);
    }

    /**
     * Whether `$at` lies in one of the sorted, disjoint `$spans`.
     *
     * @param array<array{0: int, 1: int}> $spans
     * @param int $at
     *
     * @return bool
     */
    private static function within(array $spans, int $at): bool
    {
        $low = 0;
        $high = count($spans);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($spans[$middle][1] <= $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low < count($spans) && $spans[$low][0] <= $at;
    }

    /**
     * The end of a mention name behind the at-sign at `$at`: a word, then words and `-`, with interior dots.
     */
    private static function mentionEnd(string $source, int $at): int
    {
        $end = $at + 1;
        if (!self::isAsciiWord(self::at($source, $end))) {
            return -1;
        }
        for (;;) {
            while (self::isAsciiWord(self::at($source, $end)) || self::at($source, $end) === '-') {
                $end++;
            }
            if (self::at($source, $end) !== '.' || !self::isAsciiWord(self::at($source, $end + 1))) {
                return $end;
            }
            $end++;
        }
    }

    private static function issueEnd(string $source, int $at): int
    {
        $end = $at + 1 + strspn($source, '0123456789', $at + 1);
        $next = self::at($source, $end);
        if ($end === $at + 1 || self::isAsciiWord($next) || ($next !== '' && str_contains('-#/', $next))) {
            return -1;
        }

        return $end;
    }

    /**
     * The end of the token whose sigil stands at `$at`, or -1 where its left boundary or its shape rules it out.
     */
    private static function tokenEnd(string $source, int $at, string $sigil): int
    {
        $before = self::at($source, $at - 1);
        if (self::isAsciiWord($before) || $before === '/' || $before === $sigil) {
            return -1;
        }
        if ($sigil === '#') {
            return self::issueEnd($source, $at);
        }

        return $before === '.' || $before === '-' ? -1 : self::mentionEnd($source, $at);
    }

    /**
     * A balanced `](...)` run inside a code span reads as a destination to a host, as 0.1 masked it.
     *
     * @param string $text
     * @param int $offset
     *
     * @return array<array{0: int, 1: int}>
     */
    private static function codeDestinations(string $text, int $offset): array
    {
        $out = [];
        $first = strpos($text, '[');
        if ($first === false) {
            return $out;
        }
        $closes = self::parenCloses($text);
        for ($at = strpos($text, '](', $first + 1); $at !== false; $at = strpos($text, '](', $at + 1)) {
            $close = $closes[$at + 1] ?? null;
            if ($close === null || self::at($text, $at - 1) === '\\') {
                continue;
            }
            $out[] = [$offset + $at + 2, $offset + $close];
            $at = $close;
        }

        return $out;
    }

    /**
     * The closing parenthesis of each balanced opening one, by the offset of the opener; a backslash skips a byte.
     *
     * @param string $text
     *
     * @return array<int, int>
     */
    private static function parenCloses(string $text): array
    {
        $closes = [];
        $open = [];
        $length = strlen($text);
        for ($at = 0; $at < $length; $at++) {
            if ($text[$at] === '\\') {
                $at++;
            } elseif ($text[$at] === '(') {
                $open[] = $at;
            } elseif ($text[$at] === ')' && $open !== []) {
                $closes[array_pop($open)] = $at;
            }
        }

        return $closes;
    }
}
