<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-088: a round reports constructs behind a comparison stop by mapping their parsed byte positions to the
 * marked spelling of the group's expected tree.
 *
 * A `WrittenText` holds a text, its parent, its byte range and the link whose label holds it.
 *
 * @phpstan-type WrittenText array{
 *     \MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node, int, int,
 *     \MarkupCarve\Carve\Writer\Check\Node|null
 * }
 * @internal
 */
final class Unheld
{
    public function __construct(private readonly Check $c)
    {
    }

    /**
     * carve-js `reportUnheld`: the constructs of `parsed` that the written leaf block `block` does not hold.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $block
     * @param \MarkupCarve\Carve\Writer\Check\Node $parsed
     */
    public function report(Node $block, Node $parsed): void
    {
        $source = $this->c->source;
        $stop = $this->c->stopNode;
        $writer = $this->c->w->groupWriter;
        $stageB = $this->c->stageB;
        if (
            $source === null || $parsed->start === null || !$writer instanceof TreeGroupWriter
            || (!$stageB && ($stop === null || !self::opensFrom($parsed->children(), $this->c->stopByte)))
        ) {
            return;
        }
        $candidate = $writer->marked($this->c->w, $this->c->w->group);
        $spelling = $candidate['source'] ?? null;
        if (!is_string($spelling)) {
            return;
        }
        $shift = $source === $spelling ? 0 : (substr($source, 1) === $spelling ? 1 : -1);
        if ($shift < 0) {
            return;
        }
        $this->reportMarked($block, $parsed, $stop, $source, $spelling, $candidate, $shift);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private static function opensFrom(array $nodes, int $from): bool
    {
        $pending = $nodes;
        while (($node = array_pop($pending)) !== null) {
            if ($node->end === null || $node->end <= $from) {
                continue;
            }
            if ($node->kind !== NodeType::Text && $node->kind !== NodeType::SoftBreak && $node->start !== null && $node->start >= $from) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $block
     * @param \MarkupCarve\Carve\Writer\Check\Node $parsed
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $stop
     * @param string $source
     * @param string $spelling The marked spelling of the candidate.
     * @param array<string, mixed> $candidate
     * @param int $shift
     */
    private function reportMarked(
        Node $block,
        Node $parsed,
        ?Node $stop,
        string $source,
        string $spelling,
        array $candidate,
        int $shift,
    ): void {
        [$ranges, $types] = $this->traced($candidate);
        if ($ranges === null) {
            return;
        }
        $rebase = $this->groupRebase();
        $stageB = $this->c->stageB;
        $span = $stop === null ? null : ($ranges[$rebase($stop->path)] ?? null);
        if (!$stageB && $span === null) {
            return;
        }
        // C2-W-088 Stage B: every construct of the block is reported, also before and behind the stop.
        $behind = $stageB ? 0 : $span[1] + $shift;
        // As carve-js maps the written content of the block alone: no other block's text lies in its span.
        $texts = $this->writtenTexts([$block], $ranges, $rebase, $shift, $spelling);
        $held = is_string($candidate['compactNodes'] ?? null) ? $candidate['compactNodes'] : '';
        $pending = array_reverse($parsed->children());
        $offsets = [];
        // The trace gives a range to each text only.
        $behindText = static function (Node $link) use ($ranges, $rebase): bool {
            $cut = (int)strrpos($link->path, '/') + 1;

            return isset($ranges[$rebase(substr($link->path, 0, $cut) . ((int)substr($link->path, $cut) - 1))]);
        };
        while (($node = array_pop($pending)) !== null) {
            if (!$this->reportNode($node, $texts, $held, $types, $shift, $source, $behind, $offsets, $behindText) || $stageB) {
                array_push($pending, ...array_reverse($node->children()));
            }
        }
    }

    /**
     * The byte range of each written node of the trace by path, null where the trace records none, and the id of each
     * node type of the trace.
     *
     * @param array<string, mixed> $candidate
     *
     * @return array{array<string, array{int, int}>|null, array<string, int>}
     */
    private function traced(array $candidate): array
    {
        $types = [];
        foreach (is_array($candidate['nodeTypes'] ?? null) ? $candidate['nodeTypes'] : [] as $id => $type) {
            if (is_string($type) && is_int($id)) {
                $types[$type] = $id;
            }
        }
        $raw = $candidate['ranges'] ?? null;
        if (!is_array($raw)) {
            return [null, $types];
        }
        $ranges = [];
        foreach ($raw as $path => $range) {
            if (is_string($path) && is_array($range) && is_int($range[0] ?? null) && is_int($range[1] ?? null)) {
                $ranges[$path] = [$range[0], $range[1]];
            }
        }

        return [$ranges, $types];
    }

    /**
     * Maps a document path to the path of the group's own write, whose first block is `/children/0`.
     *
     * @return \Closure(string): string
     */
    private function groupRebase(): Closure
    {
        $path = ($this->c->w->group[0] ?? null)->path ?? '';
        $first = preg_match('~^/children/(\d+)~', $path, $match) === 1 ? (int)$match[1] : 0;

        return static fn (string $path): string => preg_replace_callback(
            '~^/children/(\d+)~',
            static fn (array $match): string => '/children/' . ((int)$match[1] - $first),
            $path,
        ) ?? $path;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param list<WrittenText> $texts
     * @param string $held Packed source offsets and type ids, in source order.
     * @param array<string, int> $types
     * @param int $shift
     * @param int $behind
     * @param string $source
     * @param array<int, array<int, int>> $offsets The value offset of each written byte, per text, filled on use.
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node): bool $behindText Whether a text stands directly before a node.
     */
    private function reportNode(
        Node $node,
        array $texts,
        string $held,
        array $types,
        int $shift,
        string $source,
        int $behind,
        array &$offsets,
        Closure $behindText,
    ): bool {
        $at = $node->start;
        if (
            $at === null || $at < $behind || $node->kind === NodeType::Text || $node->kind === NodeType::SoftBreak
            || self::heldAt($held, $types[$node->type] ?? null, $at - $shift)
        ) {
            return false;
        }
        $shift = Compare::openerShift($node);
        $opener = $this->ownerOf($texts, $source, $at + $shift, $offsets)
            ?? ($shift > 0 ? $this->ownerOf($texts, $source, $at, $offsets) : null);
        if ($opener === null) {
            return false;
        }
        [$text, $owner, $offset, $link] = $opener;
        // In Stage B, a nested construct on literal bracket content reports its kind; a case-five repair alone does not.
        if (!$this->c->stageB && (($text->value ?? '')[$offset] ?? '') === Atom::OPEN && isset(Compare::BRACKETED[$owner->type])) {
            return true;
        }
        if (self::readsIntoCloser($owner, $text, $offset)) {
            return true;
        }
        $late = $node->kind === NodeType::Link ? $link : null;
        $place = $this->c->compare()->escapeAt($text, $offset)
            ? $this->c->last() : $this->rowEscape($text, $offset, $late, $behindText);
        if ($place !== null) {
            Check::add($this->c->constructs, $place);
        }

        return true;
    }

    /**
     * Whether the range-only trace wrote a node of `type` at `at`.
     */
    private static function heldAt(string $held, ?int $type, int $at): bool
    {
        if ($type === null || $at < 0) {
            return false;
        }
        $key = pack('N2', $at >> 32, $at & 0xFFFFFFFF);
        $low = 0;
        $high = intdiv(strlen($held), 12);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if (strcmp(substr($held, $middle * 12, 8), $key) < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        for ($at = $low * 12, $length = strlen($held); $at + 12 <= $length; $at += 12) {
            if (substr($held, $at, 8) !== $key) {
                break;
            }
            if (substr($held, $at + 8, 4) === pack('N', $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<string, array{int, int}> $ranges
     * @param \Closure(string): string $rebase
     * @param int $shift
     * @param string $spelling The marked spelling, without the optional leading read-back blank.
     *
     * @return list<WrittenText>
     */
    private function writtenTexts(array $group, array $ranges, Closure $rebase, int $shift, string $spelling): array
    {
        $texts = [];
        $pending = [];
        foreach ($group as $node) {
            $pending[] = [$node, $node, null];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $owner, $link] = $item;
            $range = $ranges[$rebase($node->path)] ?? null;
            if ($node->kind === NodeType::Text && $range !== null) {
                $mapped = $this->pairedPrefixRange($spelling, $node, $owner, $range);
                $texts[] = [$node, $owner, $mapped[0] + $shift, $mapped[1] + $shift, $link];
            }
            $innerLink = match (true) {
                $node->kind === NodeType::Link => $node,
                isset(Compare::BRACKETED[$node->type]) => null,
                default => $link,
            };
            // C2-A-175: as in carve-js `mapWritten`, ruby pair text is no text of the map.
            foreach ($node->kind === NodeType::Ruby ? [] : $node->slotLists() as $children) {
                $note = $node->kind === NodeType::InlineFootnote;
                foreach ($this->mappedChildren($children, $ranges, $rebase, $spelling, $note) as $child) {
                    $pending[] = [$child, $node, $innerLink];
                }
            }
        }
        usort($texts, static fn (array $a, array $b): int => $a[2] <=> $b[2]);

        return $texts;
    }

    /**
     * A braced pair's opening mark can have the same bytes as its first text child. The written-content comparison
     * finds the child's spelling at the pair opener in that case, before its traced range (C2-W-088).
     *
     * @param string $spelling
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param array{int, int} $range
     *
     * @return array{int, int}
     */
    private function pairedPrefixRange(string $spelling, Node $text, Node $owner, array $range): array
    {
        $mark = Compare::CLOSING_MARKS[$owner->type] ?? null;
        if ($mark === null || isset(Compare::BRACKETED[$owner->type]) || ($owner->children()[0] ?? null) !== $text) {
            return $range;
        }
        $prefix = '{' . $mark;
        if (!str_starts_with($text->value ?? '', $prefix) || $range[0] < 2 || substr($spelling, $range[0] - 2, 2) !== $prefix) {
            return $range;
        }
        $length = $range[1] - $range[0];
        if (substr($spelling, $range[0] - 2, $length) !== substr($spelling, $range[0], $length)) {
            return $range;
        }

        return [$range[0] - 2, $range[1] - 2];
    }

    /**
     * As carve-js `mapWritten`, the siblings up to the first one whose spelling the written group does not hold in order:
     * a node written into another (C2-W-112) leaves the texts behind it unmapped.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param array<string, array{int, int}> $ranges
     * @param \Closure(string): string $rebase
     * @param string $spelling The marked spelling already built for this report.
     * @param bool $note
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function mappedChildren(array $children, array $ranges, Closure $rebase, string $spelling, bool $note): array
    {
        $w = $this->c->w;
        $lost = array_filter($children, $w->isLost(...)) !== [];
        if (!$lost && !$note) {
            return $children;
        }
        $at = 0;
        foreach ($children as $k => $child) {
            $range = $ranges[$rebase($child->path)] ?? null;
            if ($child->kind === NodeType::Text && $range !== null) {
                $at = max($at, $range[1]);

                continue;
            }
            if ($note) {
                $w->treeGroupState()->placeMappedCaret($child, $children[$k - 1] ?? null);
            }
            // A span gets its caret decision in the owner. Only a link adds one when spelled alone.
            $flags = $this->c->flags;
            if ($note && $child->kind === NodeType::Span) {
                $flags |= Spell::IN_NOTE;
            }
            $spelled = $w->spell->inline($w, $child, $flags);
            if ($spelled === '') {
                continue;
            }
            $start = strpos($spelling, $spelled, $at);
            if ($start === false) {
                return array_slice($children, 0, $k);
            }
            $at = $start + strlen($spelled);
        }

        return $children;
    }

    /**
     * @param list<WrittenText> $texts
     * @param int $at
     * @param string $source
     * @param array<int, array<int, int>> $offsets
     *
     * @return array{
     *     \MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node, int,
     *     \MarkupCarve\Carve\Writer\Check\Node|null
     * }|null
     */
    private function ownerOf(array $texts, string $source, int $at, array &$offsets): ?array
    {
        $low = 0;
        $high = count($texts);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($texts[$middle][2] <= $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        [$text, $owner, $start, $end, $link] = $texts[$low - 1] ?? [null, null, 0, 0, null];
        if (!$text instanceof Node || $at >= $end) {
            return null;
        }
        // carve-js `valueOffset`: each text maps its written bytes once, so a long run is not walked per opener.
        $offsets[$low - 1] ??= $this->valueOffsets($text->value ?? '', $source, $start, $end);
        $valueAt = $offsets[$low - 1][$at] ?? null;

        return $valueAt === null ? null : [$text, $owner, $valueAt, $link];
    }

    /**
     * The value offset of each byte in `[$start, $end)` of `$source` that spells a character of `$value`.
     *
     * @return array<int, int>
     */
    private function valueOffsets(string $value, string $source, int $start, int $end): array
    {
        $map = [];
        $length = strlen($value);
        for ($sourceAt = $start, $valueAt = 0; $sourceAt < $end && $valueAt < $length; $sourceAt++) {
            if (($source[$sourceAt] ?? '') === $value[$valueAt]) {
                $map[$sourceAt] = $valueAt++;
            }
        }

        return $map;
    }

    /**
     * C2-W-088: a row backslash of the bare round (carve#7900) does not cancel the kind of the construct reported there,
     * nor does a case-five backslash on a bracket in the label of `$link` where the parse opened that link late, so its
     * own bracket reads as text behind the text before it (carve#8458).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $link
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node): bool $behindText
     */
    private function rowEscape(Node $text, int $at, ?Node $link, Closure $behindText): ?Escape
    {
        if (!$this->c->stageB) {
            return null;
        }
        foreach ($this->c->bareRows as $place) {
            if ($place->node === $text && $place->at === $at) {
                return $place;
            }
        }
        if ($link === null || ($text->value ?? '')[$at] !== Atom::OPEN || !$behindText($link)) {
            return null;
        }
        $place = $this->c->placed($text, $at);
        if ($place !== null) {
            unset($this->c->closers[spl_object_id($place)]);
        }

        return $place;
    }

    private static function readsIntoCloser(Node $owner, Node $text, int $at): bool
    {
        $value = $text->value ?? '';

        return ($value[$at] ?? '') === Marks::LBRACE && $at === strlen($value) - 1
            && Compare::lastText($owner) === $text && !isset(Compare::BRACKETED[$owner->type])
            && isset(Compare::CLOSING_MARKS[$owner->type]);
    }
}
