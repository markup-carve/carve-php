<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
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
        . '(?=[-*.)](?:\{[^\n]*\})?[ \t]+(?:\[.\][ \t]+)?\+[ \t]*$)/m';

    /**
     * Inline nodes that are text in any spelling, so a backslash cannot expose them.
     *
     * @var array<string, true>
     */
    private const PLAIN = ['text' => true, 'soft_break' => true, 'hard_break' => true];

    /**
     * How often an attached line is read again for a construct its last backslash exposed.
     *
     * @var int
     */
    private const EXPOSE_ROUNDS = 8;

    /**
     * @var array<int, array<int, int>> The columns of the backslashes this pass put on a line, by line index.
     */
    private array $added = [];

    /**
     * @param array<int, string> $lines The written lines.
     */
    public function __construct(private array $lines)
    {
    }

    /**
     * @return array<int, string> The written lines, escaped.
     */
    public function escaped(): array
    {
        if (preg_match(self::CANDIDATE, implode("\n", $this->lines)) === 1) {
            $this->run();
        }

        return $this->lines;
    }

    private function run(): void
    {
        // An escaped plus reads as the refused one (C2-B-244), which can leave a later plus outside a region.
        for ($round = count($this->lines); $round > 0; $round--) {
            [$pluses, $attached] = $this->effective($this->source());
            $this->insert($pluses);
            $texts = $this->attachedTexts($this->source(), $this->shifted($attached, $pluses));
            // A text offset inside a code span or other inline node takes no backslash, so it can stay pending.
            if (!$this->insertExposing($texts) && $pluses === []) {
                return;
            }
        }
    }

    private function source(): string
    {
        return implode("\n", $this->lines) . "\n";
    }

    /**
     * The offsets of the `+` of every plus form that attaches, and the first line each marker-line plus attaches, by
     * the offset of its plus. C2-W-088 reads the bare text, where an escaped item marker before a lone `+` is a
     * marker-line plus too; its attached line is taken from that reading, every other plus from the written text.
     *
     * @param string $source
     *
     * @return array{0: array<int, int>, 1: array<int, array{0: int, 1: int}>}
     */
    private function effective(string $source): array
    {
        [$pluses, $attached] = $this->events($source, [], true);
        preg_match_all(self::ESCAPED_MARKER, $source, $found, PREG_OFFSET_CAPTURE);
        if ($found[0] === []) {
            return [$pluses, $attached];
        }
        $bare = '';
        $from = 0;
        // Each removed backslash, as the offset in the bare text the character behind it takes.
        $behind = [];
        foreach ($found[0] as $k => [, $at]) {
            $bare .= substr($source, $from, $at - $from);
            $from = $at + 1;
            $behind[] = $at - $k;
        }
        $bare .= substr($source, $from);

        return [$pluses, $attached + $this->events($bare, $behind, false)[1]];
    }

    /**
     * The effective plus forms of `text`: with `live`, those on lines that kept their marker escape; else those whose
     * marker line lost a backslash at `behind`. Offsets are mapped back to the written text.
     *
     * @param string $text
     * @param array<int, int> $behind Ascending.
     * @param bool $live
     *
     * @return array{0: array<int, int>, 1: array<int, array{0: int, 1: int}>}
     */
    private function events(string $text, array $behind, bool $live): array
    {
        $sink = new TreeSink($text);
        $parser = new BlockParser($sink);
        $parser->parse($text);
        $pluses = [];
        $attached = [];
        foreach ($parser->plusEvents as $event) {
            $dead = $this->before($behind, $event->at + 1) !== $this->before($behind, $event->ls);
            if ($event->refused !== null || $dead === $live) {
                continue;
            }
            $at = $event->at + $this->before($behind, $event->at + 1);
            if ($live) {
                $pluses[$at] = $at;
            }
            [$ls, $le] = $event->lines[0] ?? [-1, -1];
            if ($event->marker && $ls >= 0 && $sink->root !== null && $this->opensBlock($sink->root, $ls, $le)) {
                $attached[$at] = [$ls + $this->before($behind, $ls + 1), $le + $this->before($behind, $le + 1)];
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
    private function opensBlock(Node $node, int $from, int $to): bool
    {
        $children = array_values($node->children ?? []);
        $count = count($children);
        for ($k = $this->endingAfter($children, $from); $k < $count && $children[$k]->start < $to; $k++) {
            $child = $children[$k];
            if ($child->type === 'paragraph') {
                continue;
            }
            if ($child->start >= $from || (!isset(Node::INLINE_PARENTS[$child->type]) && $this->opensBlock($child, $from, $to))) {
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
    private function endingAfter(array $children, int $at): int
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
    private function before(array $offsets, int $at): int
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
    private function shifted(array $attached, array $pluses): array
    {
        $moved = [];
        foreach ($attached as $plus => [$ls, $le]) {
            $moved[$plus + $this->before($pluses, $plus + 1)] = [$ls + $this->before($pluses, $ls), $le + $this->before($pluses, $le)];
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
    private function attachedTexts(string $source, array $attached): array
    {
        if ($attached === []) {
            return [];
        }
        $sink = new TreeSink($source);
        (new BlockParser($sink))->parse($source);
        $texts = [];
        foreach ($attached as $plus => [$ls, $le]) {
            $paragraph = $sink->root === null ? null : $this->paragraphAt($sink->root, $plus);
            $spans = $paragraph->lines ?? [];
            $count = count($spans);
            for ($k = 0; $k + 1 < $count; $k += 2) {
                if ($spans[$k] >= $ls && $spans[$k] < $le) {
                    $at = $this->textEscape($source, $spans[$k]);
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
    private function textEscape(string $source, int $at): int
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
    private function paragraphAt(Node $node, int $at): ?Node
    {
        $children = array_values($node->children ?? []);
        $child = $children[$this->endingAfter($children, $at)] ?? null;
        if ($child === null || $child->start > $at) {
            return null;
        }

        return $child->type === 'paragraph' ? $child : $this->paragraphAt($child, $at);
    }

    /**
     * C2-W-088: puts the backslashes of attached lines, then verifies those lines: a construct a backslash exposed, as
     * a brace that no longer holds `#a` in `{#a}`, takes the backslash on its opener in turn. An opener inside a
     * code span, dash or other inline node the lines spell belongs to that node, not to text, and stays bare.
     *
     * @param array<int, int> $texts Ascending.
     *
     * @return bool Whether a backslash went in.
     */
    private function insertExposing(array $texts): bool
    {
        if ($texts === []) {
            return false;
        }
        $starts = $this->lineStarts();
        $lines = [];
        foreach ($texts as $at) {
            $lines[$this->before($starts, $at + 1) - 1] = true;
        }
        [$before, $spans] = $this->inlineStarts($lines);
        $inside = [];
        foreach ($spans as [$start, $end]) {
            for ($k = $this->before($texts, $start); $k < $this->before($texts, $end); $k++) {
                $inside[$texts[$k]] = true;
            }
        }
        $outside = array_values(array_filter($texts, static fn (int $at): bool => !isset($inside[$at])));
        if ($outside === []) {
            return false;
        }
        $this->insert($outside);
        for ($round = 0; $round < self::EXPOSE_ROUNDS; $round++) {
            $exposed = array_values(array_diff_key($this->inlineStarts($lines)[0], $before));
            sort($exposed);
            if ($exposed === []) {
                break;
            }
            $this->insert($exposed);
        }

        return true;
    }

    /**
     * The inline constructs on the lines: their punctuation openers by line, type and the column they had before this
     * pass, and the spans of all of them.
     *
     * @param array<int, true> $lines
     *
     * @return array{0: array<string, int>, 1: array<int, array{0: int, 1: int}>}
     */
    private function inlineStarts(array $lines): array
    {
        $source = $this->source();
        $lineStarts = $this->lineStarts();
        $first = min([...array_keys($lines), count($lineStarts) - 1]);
        $last = max([...array_keys($lines), 0]);
        $from = $lineStarts[$first] ?? 0;
        $to = $lineStarts[$last + 1] ?? strlen($source);
        $starts = [];
        $spans = [];
        $read = new NodeRead();
        $pending = [[(new ReadbackParse())->tree($source, true), false]];
        while ($pending !== []) {
            [$node, $inline] = array_pop($pending);
            $inline = $inline || $read->holdsInlines($node->type());
            foreach ($read->childList($node) as $child) {
                if (!$child instanceof AstNode) {
                    continue;
                }
                [$start, $end] = $this->span($read, $child);
                if ($end <= $from || $start >= $to) {
                    continue;
                }
                $pending[] = [$child, $inline];
                $line = $this->before($lineStarts, $start + 1) - 1;
                $type = $child->type()->value;
                if (!$inline || isset(self::PLAIN[$type]) || !isset($lines[$line])) {
                    continue;
                }
                $spans[] = [$start, $end];
                if (ctype_punct($source[$start] ?? '')) {
                    $column = $start - $lineStarts[$line];
                    $column -= $this->before($this->added[$line] ?? [], $column);
                    $starts[$line . ':' . $type . ':' . $column] = $start;
                }
            }
        }

        return [$starts, $spans];
    }

    /**
     * The source range of a node, `[-1, -1]` where it carries no position.
     *
     * @return array{int, int}
     */
    private function span(NodeRead $read, AstNode $node): array
    {
        $pos = $read->pos($node);

        return $pos === null ? [-1, -1] : [$pos->startOffset, $pos->endOffset];
    }

    /**
     * The offset each line starts at in the joined lines.
     *
     * @return array<int, int>
     */
    private function lineStarts(): array
    {
        $starts = [];
        $start = 0;
        foreach ($this->lines as $line) {
            $starts[] = $start;
            $start += strlen($line) + 1;
        }

        return $starts;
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
                $column = $offsets[$at] - $start;
                $this->lines[$i] = substr_replace($this->lines[$i], '\\', $column, 0);
                $added = [...array_map(static fn (int $c): int => $c >= $column ? $c + 1 : $c, $this->added[$i] ?? []), $column];
                sort($added);
                $this->added[$i] = $added;
            }
            $start = $end + 1;
        }
    }
}
