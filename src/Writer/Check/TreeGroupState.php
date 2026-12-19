<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\Inline;
use MarkupCarve\Carve\Writer\LinkFallback;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * The writer state's side of writing a group from the tree (C2-W-088): placing the escapes and forms the checks asked
 * for, and losing what cannot be written.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class TreeGroupState
{
    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * The escapes carve-js `placeEscapes` puts in the writer state while it writes, placed before the write so the
     * rounds compare against them: the leading caret of link or span text (C2-W-125 case five, `escapeLeadingCaret`),
     * the doubled backslash that ends a text (C2-W-097, `doubleLastBackslash`), a backtick glued behind code
     * (`escapeGluedBacktick`), the open braces before the closer of a line comment (`braceBeforeCommentCloser`), the `]`
     * behind a pair that holds a text `^[` (`spanClosingBracket`) and the `{` that ends a text beside a bare pair
     * (`braceBesidePair`).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function placeEscapes(array $group): void
    {
        // Each list with the flags carve-js writes it with, and whether it is the content of a pair (AT_PAIRED_END).
        $pending = array_map(static fn (Node $node): array => [$node, 0], $group);
        while (($item = array_pop($pending)) !== null) {
            [$node, $flags] = $item;
            $paired = isset(Marks::BARE[$node->type]);
            $flags |= match ($node->kind) {
                NodeType::Emphasis => Spell::IN_EMPHASIS,
                NodeType::Strong => Spell::IN_STRONG,
                NodeType::Link => Spell::IN_BRACKET,
                NodeType::InlineFootnote => Spell::IN_NOTE,
                default => 0,
            };
            $children = $node->children();
            $count = count($children);
            foreach ($children as $at => $child) {
                $before = $children[$at - 1] ?? null;
                if (($flags & Spell::IN_NOTE) === 0 && $this->caretLeads($child, $before)) {
                    $this->placeEscape($child->children()[0], 0);
                }
                if ($child->kind === NodeType::Text) {
                    $next = $children[$at + 1] ?? null;
                    $after = $children[$at + 2] ?? null;
                    $this->doubleLastBackslash($child, $next, $flags);
                    $this->placeTextEscapes($child, $before, $next, $after, $flags);
                    $this->braceBesidePair($child, $next, $after, $paired && $at === $count - 1, $flags);
                }
                $pending[] = [$child, $flags];
            }
        }
    }

    /**
     * C2-W-097: a backslash that ends a text is written as two where what follows it is ASCII punctuation, a space or
     * the end of a line: the end of a list of inlines is the closing mark of its node or the end of the content
     * (carve-js `doubleLastBackslash`).
     */
    private function doubleLastBackslash(Node $text, ?Node $next, int $flags): void
    {
        $value = $text->value ?? '';
        $last = strlen($value) - 1;
        if ($last < 0 || $value[$last] !== Atom::ESCAPE) {
            return;
        }
        $escapes = $this->w->escapesOf($text);
        if ($escapes !== [] && $escapes[count($escapes) - 1] === $last) {
            return;
        }
        if ($next !== null && !$next->isBreak()) {
            $spelled = $this->w->spell->inline($this->w, $next, $flags & ~Spell::IN_NOTE);
            if ($spelled !== '' && $spelled[0] !== ' ' && !Compare::isAsciiPunctuation($spelled[0])) {
                return;
            }
        }
        $this->placeEscape($text, $last);
    }

    private function placeTextEscapes(Node $text, ?Node $before, ?Node $next, ?Node $after, int $flags): void
    {
        $value = $text->value ?? '';
        $code = in_array($before?->kind, Position::RUN_END_KINDS, true)
            && $before->field('attrs') === null;
        if ($code && str_starts_with($value, Atom::TICK)) {
            $this->placeEscape($text, 0);
        }
        $this->braceBeforeCommentCloser($text, $next, $after, $flags);
        $closing = strpos($value, Atom::CLOSE);
        if ($closing === false || ($before?->kind !== NodeType::Strong && $before?->kind !== NodeType::Emphasis)) {
            return;
        }
        foreach ($before->children() as $child) {
            if ($child->kind === NodeType::Text && preg_match('/^\^\[[^\]]*\[/', $child->value ?? '') === 1) {
                $this->placeEscape($text, $closing);

                return;
            }
        }
    }

    /**
     * The braces of a text that open a pair before the closer of a note or link which a line comment behind the text
     * would take (carve-js `braceBeforeCommentCloser`).
     */
    private function braceBeforeCommentCloser(Node $text, ?Node $comment, ?Node $after, int $flags): void
    {
        if (
            $comment?->kind !== NodeType::Comment || $comment->field('form') !== 'line' || $after !== null
            || ($flags & (Spell::IN_NOTE | Spell::IN_BRACKET)) === 0
        ) {
            return;
        }
        foreach (TreeGroupWriter::unclosedBraces($text->value ?? '') as $at) {
            $this->placeEscape($text, $at);
        }
    }

    /**
     * C2-W-069: a `{` that ends a text before a bare pair, or at the end of the content of a pair, would open a braced
     * pair with its mark (carve-js `braceBesidePair`).
     */
    private function braceBesidePair(Node $text, ?Node $next, ?Node $after, bool $pairedEnd, int $flags): void
    {
        $value = $text->value ?? '';
        if (!str_ends_with($value, Marks::LBRACE)) {
            return;
        }
        $mark = Marks::BARE[$next->type ?? ''] ?? null;
        $pairedNext = $next !== null && $mark !== null && !$this->bracedPair($next, $flags)
            && !TreeGroupWriter::bracedBy($after, $mark);
        if ($pairedNext || $pairedEnd) {
            $this->placeEscape($text, strlen($value) - 1);
        }
    }

    private function bracedPair(Node $pair, int $flags): bool
    {
        return (new PairForm())->bracedAnyway($pair, ($flags & Spell::IN_EMPHASIS) !== 0, ($flags & Spell::IN_STRONG) !== 0)
            || ($this->w->forms[spl_object_id($pair)] ?? 0) > 0;
    }

    private function placeEscape(Node $text, int $at): void
    {
        if (!in_array($at, $this->w->escapesOf($text), true)) {
            $this->w->roundState()->addEscapes([new Escape($text, $at)]);
        }
    }

    private function caretLeads(Node $node, ?Node $before): bool
    {
        $first = $node->children()[0] ?? null;
        if ($first?->kind !== NodeType::Text || !str_starts_with($first->value ?? '', Atom::CARET)) {
            return false;
        }
        if ($node->kind === NodeType::Link) {
            $form = $node->field('refForm');
            $key = $node->field('key');
            $keyIsContent = in_array($form, Position::CONTENT_KEYS, true) && is_string($key) && str_starts_with($key, Atom::CARET);

            return !$keyIsContent && !isset($this->w->caseEightLinks[spl_object_id($node)])
                && $this->w->recordedRaw($node) === null;
        }
        if ($node->kind !== NodeType::Span) {
            return false;
        }
        $value = $before?->kind === NodeType::Text ? $before->value ?? '' : '';
        $bang = str_ends_with($value, Atom::IMAGE) && !in_array(strlen($value) - 1, $this->w->escapesOf($before), true);

        return !$bang;
    }

    /**
     * The losses the carve-js writer reports while it writes `nodes`: a paragraph, heading or term with no content
     * (`textLeaf`), and each code span glued behind another one, whose run is written as one span (`codeRunEnd`,
     * C2-W-112).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function loseWritten(array $nodes): void
    {
        foreach ($nodes as $at => $node) {
            if ($at > 0 && Compare::joinsNextCode($nodes, $at - 1)) {
                $this->w->lose($node, null);
            }
            if ($node->kind === NodeType::Ruby || $node->kind === NodeType::SmallCaps) {
                $this->w->lose($node, null);
                $this->markLostContent($node);
            }
            if ($node->kind === NodeType::Ruby) {
                foreach ($node->slot('pairs') ?? [] as $pair) {
                    $this->loseWritten($pair->slot('base') ?? []);
                    $this->loseWritten($pair->slot('annotation') ?? []);
                }
            }
            $children = $node->children();
            if (isset(TreeGroupWriter::TEXT_LEAVES[$node->type]) && $children === []) {
                $this->w->lose($node, null);
            } elseif ($children !== []) {
                $this->loseWritten($children);
            }
        }
    }

    /**
     * C2-A-175: records the pair text of the lost `node`, which takes only bracket escapes (`Compare::escapeAt`).
     */
    private function markLostContent(Node $node): void
    {
        foreach ($node->writtenInlines() as $child) {
            if ($child->kind === NodeType::Text) {
                $this->w->shared->lostContent[spl_object_id($child)] = true;
                $this->w->shared->held[] = $child;
            }
        }
    }

    /**
     * carve-js `escapeBacktickKind`, which each block writer runs on its inline content before it writes it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function escapeBacktickKinds(array $nodes): void
    {
        $backticks = new BacktickKind();
        foreach ($nodes as $node) {
            foreach ($node->slot('title') ?? [] as $title) {
                $backticks->escape($this->w, [$title]);
            }
            // A caption writes its inline content as a block writer does.
            $this->escapeBacktickKinds($node->slot('caption') ?? []);
            if (isset(TreeGroupWriter::INLINE_LEAVES[$node->type])) {
                $backticks->escape($this->w, $node->children());
            } else {
                $this->escapeBacktickKinds($node->children());
            }
        }
    }

    /**
     * carve-js `gluedPart`: a pair the write braced for its neighbors takes the braced form, glued, so the next round
     * decides it again (carve#6420).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<string, true> $paths
     * @param string $prefix
     */
    public function glue(array $group, array $paths, string $prefix = '/children'): void
    {
        $pending = [];
        foreach ($group as $at => $node) {
            $pending[] = [$node, "{$prefix}/{$at}"];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $path] = $item;
            if (isset($paths[$path])) {
                $id = spl_object_id($node);
                if (!isset($this->w->forms[$id])) {
                    $this->w->glued[$id] = true;
                }
                $this->w->forms[$id] = 1;
            }
            foreach ($node->slotLists() as $name => $list) {
                foreach ($list as $at => $child) {
                    $single = $child->path === "{$node->path}/{$name}";
                    $pending[] = [$child, $single ? "{$path}/{$name}" : "{$path}/{$name}/{$at}"];
                }
            }
        }
    }

    /**
     * C2-W-125 case five: a bracket without a partner in link text would take the link's own closer. The rounds write
     * these brackets bare until their first parse asks for a change inside a link (`linkFallback`), so a bare closer
     * reports the kinds of what it lets form (C2-W-088, carve#6656). True where the escapes of `w` changed.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    public function escapeLoneLinkBrackets(array $group, AstNode $tree): bool
    {
        [$positions] = (new LinkFallback(new NodeRead()))->positions($tree);
        if ($positions === []) {
            return false;
        }
        $this->w->sawLink = true;
        if (!$this->w->linkFallback) {
            return false;
        }
        $texts = [];
        foreach ($group as $at => $node) {
            TreeGroupWriter::noteTexts($node, "/children/{$at}", $texts);
        }
        $changed = false;
        foreach ($positions as $path => $offsets) {
            $text = $texts[$path] ?? null;
            if ($text === null) {
                continue;
            }
            $id = spl_object_id($text);
            $this->w->linkLone[$id] = array_keys($offsets);
            $current = $this->w->escapes[$id] ?? [];
            $added = array_diff(array_keys($offsets), $current);
            if ($added === []) {
                continue;
            }
            $merged = [...$current, ...$added];
            sort($merged);
            $this->w->escapes[$id] = $merged;
            $this->w->escaped[$id] = $text;
            foreach ($added as $offset) {
                $this->w->linkPlaced[$id][$offset] = true;
            }
            $changed = true;
        }

        return $changed;
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Writer\Check\Node> $paragraphs
     * @param array<string, array{int, int}> $ranges
     * @param list<int> $lineStarts
     * @param string $compactNodes The packed inline node starts of the candidate (`RepairTrace::decode()`).
     */
    public function notePlaces(array $paragraphs, array $ranges, array $lineStarts, string $compactNodes = ''): void
    {
        $starts = TreeGroupWriter::firstOffsets($paragraphs, $ranges);
        $nodeStarts = $this->nodeStarts($compactNodes);
        foreach ($paragraphs as $path => $node) {
            $start = $starts[$path] ?? null;
            if ($start === null) {
                continue;
            }
            $line = 0;
            $high = count($lineStarts) - 1;
            while ($line < $high) {
                $middle = ($line + $high + 1) >> 1;
                if ($lineStarts[$middle] <= $start) {
                    $line = $middle;
                } else {
                    $high = $middle - 1;
                }
            }
            // A paragraph that opens with an inline node starts at its opener, not at its first text (carve-js `starts`).
            $start = $this->firstNodeOnLine($nodeStarts, $lineStarts[$line], $start);
            $column = $start - $lineStarts[$line];
            if ($column < WriterState::PLACE_COLUMNS) {
                $this->w->starts[] = [$node, $line * WriterState::PLACE_COLUMNS + $column];
            }
        }
    }

    /**
     * @return list<int>
     */
    private function nodeStarts(string $compact): array
    {
        $places = [];
        for ($at = 0, $length = strlen($compact); $at + 12 <= $length; $at += 12) {
            $entry = unpack('Nhigh/Nlow', substr($compact, $at, 8));
            $high = $entry['high'] ?? null;
            $low = $entry['low'] ?? null;
            if (is_int($high) && is_int($low)) {
                $places[] = ($high << 32) | $low;
            }
        }
        sort($places);

        return $places;
    }

    /**
     * The first inline node start in `[$lineStart, $start]`, else `$start`.
     *
     * @param list<int> $places
     * @param int $start
     * @param int $lineStart
     */
    private function firstNodeOnLine(array $places, int $lineStart, int $start): int
    {
        $low = 0;
        $high = count($places);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($places[$middle] < $lineStart) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return isset($places[$low]) && $places[$low] < $start ? $places[$low] : $start;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param array<string, true> $open
     * @param array<string, bool> $forms
     */
    public function markReadonlyForms(Node $node, string $path, array $open, array &$forms): void
    {
        if ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) {
            $id = spl_object_id($node);
            $anyway = (new PairForm())->bracedAnyway($node, isset($open['emphasis']), isset($open['strong']));
            if ($anyway && !isset($this->w->bracedAnyway[$id])) {
                $this->w->bracedAnyway[$id] = true;
                $this->w->shared->held[] = $node;
            }
            $forms[$path] = $anyway || ($this->w->forms[$id] ?? 0) > 0;
            $open[$node->type] = true;
        }
        foreach ($node->slotLists() as $name => $list) {
            foreach ($list as $at => $child) {
                $own = $child->path === "{$node->path}/{$name}" ? "{$path}/{$name}" : "{$path}/{$name}/{$at}";
                $this->markReadonlyForms($child, $own, $open, $forms);
            }
        }
    }

    /**
     * Gives each emphasis and strong node below `node` its form (carve-js `bracedPair`): braced for its content or
     * place, which `bracedAnyway` records, or where a round asked for it (`forms`), and bare otherwise.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param array<DecodedValue> $array `node` as its array, changed in place.
     * @param array<string, true> $open The kinds of the emphasis and strong nodes around `node`.
     * @param bool $note
     */
    public function markForms(Node $node, array &$array, array $open, bool $note = false): void
    {
        if ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) {
            $id = spl_object_id($node);
            $anyway = (new PairForm())->bracedAnyway($node, isset($open['emphasis']), isset($open['strong']));
            if ($anyway && $note && !isset($this->w->bracedAnyway[$id])) {
                $this->w->bracedAnyway[$id] = true;
                $this->w->shared->held[] = $node;
            }
            $array[Inline::BRACED_FORM] = $anyway || ($this->w->forms[$id] ?? 0) > 0;
            $open[$node->type] = true;
        }
        foreach ($node->slotLists() as $name => $list) {
            if (!is_array($array[$name] ?? null)) {
                continue;
            }
            foreach ($list as $at => $child) {
                if ($child->path === "{$node->path}/{$name}") {
                    $this->markForms($child, $array[$name], $open, $note);
                } elseif (is_array($array[$name][$at] ?? null)) {
                    $this->markForms($child, $array[$name][$at], $open, $note);
                }
            }
        }
    }
}
