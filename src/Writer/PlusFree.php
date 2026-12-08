<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Node;

/**
 * C2-W-161: the writer spells no plus form. A text `+` its lines leave where a plus attaches takes the backslash
 * (C2-W-090), which the block parser alone decides: the next line can come from any host, item or quote around it.
 * C2-W-088 reads the bare text, where the line the plus attaches is a block of its own, so the punctuation that
 * starts that line's text takes the backslash too.
 *
 * @internal
 */
final class PlusFree
{
    /**
     * @var string
     */
    private const ALNUM = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * A line that could hold a plus form: a lone `+`, after a marker or at column 0.
     *
     * @var string
     */
    private const CANDIDATE = '/(?:^|[ \t])\+[ \t]*$/m';

    /**
     * The backslash of an escaped item marker whose line text is a lone `+`: bare, it is a marker-line plus.
     *
     * @var string
     */
    private const ESCAPED_MARKER = '/(?:^|[ \t])(?:[0-9]{1,9}|[A-Za-z]|[IVXLCDMivxlcdm]{2,9})?\K\\\\'
        . '(?=[-*.)][ \t]+(?:\[.\][ \t]+)?\+[ \t]*$)/m';

    /**
     * @param array<int, string> $lines The written lines.
     */
    private function __construct(private array $lines)
    {
    }

    /**
     * @param array<int, string> $lines The written lines, escaped in place.
     *
     * @return void
     */
    public static function escape(array &$lines): void
    {
        if (preg_match(self::CANDIDATE, implode("\n", $lines)) !== 1) {
            return;
        }
        $pass = new self($lines);
        $pass->run();
        $lines = $pass->lines;
    }

    private function run(): void
    {
        // An escaped plus reads as the refused one (C2-B-244), which can leave a later plus outside a region.
        for ($round = count($this->lines); $round > 0; $round--) {
            [$pluses, $attached] = self::effective($this->source());
            $this->insert($pluses);
            $texts = self::attachedTexts($this->source(), self::shifted($attached, $pluses));
            $this->insert($texts);
            if ($pluses === [] && $texts === []) {
                return;
            }
        }
    }

    private function source(): string
    {
        return implode("\n", $this->lines) . "\n";
    }

    /**
     * The offsets of the `+` of every plus form that attaches in the bare text, and the first line each marker-line
     * plus attaches, by the offset of its plus.
     *
     * @param string $source
     *
     * @return array{0: array<int, int>, 1: array<int, array{0: int, 1: int}>}
     */
    private static function effective(string $source): array
    {
        preg_match_all(self::ESCAPED_MARKER, $source, $found, PREG_OFFSET_CAPTURE);
        $removed = array_map(static fn (array $match): int => $match[1], $found[0]);
        $bare = '';
        $from = 0;
        // Each removed backslash, as the offset in the bare text the character behind it takes.
        $behind = [];
        foreach ($removed as $k => $at) {
            $bare .= substr($source, $from, $at - $from);
            $from = $at + 1;
            $behind[] = $at - $k;
        }
        $bare .= substr($source, $from);
        $sink = new TreeSink($bare);
        $parser = new BlockParser($sink);
        $parser->parse($bare);
        $pluses = [];
        $attached = [];
        foreach ($parser->plusEvents as $event) {
            if ($event->refused !== null) {
                continue;
            }
            $at = $event->at + self::before($behind, $event->at + 1);
            // The escaped marker already keeps this plus from attaching.
            if (self::before($behind, $event->at + 1) === self::before($behind, $event->ls)) {
                $pluses[$at] = $at;
            }
            [$ls, $le] = $event->lines[0] ?? [-1, -1];
            if ($event->marker && $ls >= 0 && $sink->root !== null && self::opensBlock($sink->root, $ls, $le)) {
                $attached[$at] = [$ls + self::before($behind, $ls + 1), $le + self::before($behind, $le + 1)];
            }
        }
        ksort($pluses);

        return [array_values($pluses), $attached];
    }

    /**
     * Whether a block other than a paragraph starts between `from` and `to`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $from
     * @param int $to
     *
     * @return bool
     */
    private static function opensBlock(Node $node, int $from, int $to): bool
    {
        $children = $node->children ?? [];
        $count = count($children);
        for ($k = self::endingAfter($children, $from); $k < $count && $children[$k]->start < $to; $k++) {
            $child = $children[$k];
            if ($child->type === 'paragraph') {
                continue;
            }
            if ($child->start >= $from || (!isset(Node::INLINE_PARENTS[$child->type]) && self::opensBlock($child, $from, $to))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of the first of the blocks, in source order, that ends after `at`.
     *
     * @param array<int, \MarkupCarve\Carve\Node> $children
     * @param int $at
     *
     * @return int
     */
    private static function endingAfter(array $children, int $at): int
    {
        $low = 0;
        $high = count($children);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($children[$mid]->end <= $at) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /**
     * How many of the ascending `offsets` lie before `at`.
     *
     * @param array<int, int> $offsets
     * @param int $at
     *
     * @return int
     */
    private static function before(array $offsets, int $at): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($offsets[$mid] < $at) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /**
     * The attached lines by the offset of their plus, both moved behind the backslashes put before them.
     *
     * @param array<int, array{0: int, 1: int}> $attached
     * @param array<int, int> $pluses Ascending.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private static function shifted(array $attached, array $pluses): array
    {
        $moved = [];
        foreach ($attached as $plus => [$ls, $le]) {
            $moved[$plus + self::before($pluses, $plus + 1)] = [$ls + self::before($pluses, $ls), $le + self::before($pluses, $le)];
        }

        return $moved;
    }

    /**
     * The offsets where an attached line continues the paragraph of its plus and its text starts with punctuation
     * that takes the backslash (C2-W-090).
     *
     * @param string $source
     * @param array<int, array{0: int, 1: int}> $attached
     *
     * @return array<int, int>
     */
    private static function attachedTexts(string $source, array $attached): array
    {
        if ($attached === []) {
            return [];
        }
        $sink = new TreeSink($source);
        (new BlockParser($sink))->parse($source);
        $texts = [];
        foreach ($attached as $plus => [$ls, $le]) {
            $paragraph = $sink->root === null ? null : self::paragraphAt($sink->root, $plus);
            $spans = $paragraph->lines ?? [];
            $count = count($spans);
            for ($k = 0; $k + 1 < $count; $k += 2) {
                if ($spans[$k] >= $ls && $spans[$k] < $le) {
                    $at = self::textEscape($source, $spans[$k]);
                    if ($at >= 0) {
                        $texts[$at] = $at;
                    }
                }
            }
        }
        ksort($texts);

        return array_values($texts);
    }

    /**
     * Where the text at `at` takes the backslash as a block opener (C2-W-090), or -1: punctuation, a hyphen run at its
     * second hyphen (C2-W-099), the delimiter behind a run of letters or digits. A backslash before punctuation, or
     * behind a hyphen, is already an escape; one pipe without another on its line opens no row (C2-B-166).
     *
     * @param string $source
     * @param int $at
     *
     * @return int
     */
    private static function textEscape(string $source, int $at): int
    {
        $c = $source[$at];
        $next = $source[$at + 1] ?? '';
        if (ctype_alnum($c)) {
            $end = $at + strspn($source, self::ALNUM, $at);

            return ($source[$end] ?? '') === '.' || ($source[$end] ?? '') === ')' ? $end : -1;
        }
        $eol = strpos($source, "\n", $at);
        $line = substr($source, $at, ($eol === false ? strlen($source) : $eol) - $at);
        if (!ctype_punct($c) || ($c === '\\' && ctype_punct($next)) || ($c === '-' && $next === '\\')) {
            return -1;
        }
        if ($c === '|' && !str_contains(substr($line, 1), '|')) {
            return -1;
        }

        return $c === '-' && $next === '-' ? $at + 1 : $at;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $at
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private static function paragraphAt(Node $node, int $at): ?Node
    {
        $children = $node->children ?? [];
        $child = $children[self::endingAfter($children, $at)] ?? null;
        if ($child === null || $child->start > $at) {
            return null;
        }

        return $child->type === 'paragraph' ? $child : self::paragraphAt($child, $at);
    }

    /**
     * Puts a backslash before each offset of the joined lines.
     *
     * @param array<int, int> $offsets Ascending.
     *
     * @return void
     */
    private function insert(array $offsets): void
    {
        $k = 0;
        $count = count($offsets);
        $start = 0;
        foreach ($this->lines as $i => $line) {
            if ($k >= $count) {
                return;
            }
            $end = $start + strlen($line);
            $from = $k;
            while ($k < $count && $offsets[$k] <= $end) {
                $k++;
            }
            for ($at = $k - 1; $at >= $from; $at--) {
                $this->lines[$i] = substr_replace($this->lines[$i], '\\', $offsets[$at] - $start, 0);
            }
            $start = $end + 1;
        }
    }
}
