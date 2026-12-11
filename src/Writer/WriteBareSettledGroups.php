<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\SpanMarkRows;

/**
 * C2-W-088: the groups of the bare form that the Stage B passes leave as they are, so the passes skip them.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteBareSettledGroups
{
    /**
     * The mirror of `tree` the passes compare with, its tables marked as carve-js `addSpanMarks` marks them (C2-W-145).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function passesMirror(AstNode $tree): Node
    {
        $positions = $this->parsedSource === null;
        $marks = new SpanMarkRows($this->nodeRead, $tree);

        $input = new ReadonlyInput(kinds: true, positions: $positions, nodeIds: false);

        return Node::mirrorReadonly($tree, new ReadbackPrint($input, written: true, marks: $marks->rows === [] ? null : $marks));
    }

    /**
     * The local write's source and groups where the passes may read it back: it wrote `source` and the compare trimmed
     * nothing from the tree.
     *
     * @param array{string, array<int, GroupRange>|null}|null $localRanges
     * @param string $source
     * @param array<string, array<int>> $removed
     * @param bool $spelled Whether the local write recorded every backslash it wrote (`TextWriteContext::spelling()`).
     *
     * @return array{string, array<int, GroupRange>, bool}|null
     */
    private function localForm(?array $localRanges, string $source, array $removed, bool $spelled): ?array
    {
        if ($localRanges === null || $removed !== [] || $localRanges[0] !== $source || $localRanges[1] === null) {
            return null;
        }

        return [$localRanges[0], $localRanges[1], $spelled];
    }

    /**
     * The form the passes start from, its group ranges, the groups that keep their range in it and whether the local
     * write stands in for the bare form; null where the bare write is needed. A given `form` is used as it is. The local
     * write stands in where the write has no layout and no extensions (`plain`) and it recorded every backslash it
     * wrote: a group it spells without a backslash is spelled so bare too, and the gaps between groups take no escape.
     * Its groups with a backslash go to the passes, which write them bare themselves.
     *
     * @param array{string, array<int, GroupRange>|null, array<int, true>|null}|null $form
     * @param array{string, array<int, GroupRange>, bool}|null $localForm
     * @param bool $plain
     *
     * @return array{string, array<int, GroupRange>|null, array<int, true>|null, bool}|null
     */
    private function passesStart(?array $form, ?array $localForm, bool $plain): ?array
    {
        if ($form !== null) {
            return [...$form, false];
        }
        if ($localForm === null || !$localForm[2] || !$plain || $this->inGroups) {
            return null;
        }
        // The bare write would place no backslash of C2-W-125 itself, which only an unrecorded local one stands for.
        $this->bareRepaired = false;

        return [$localForm[0], $localForm[1], null, true];
    }

    /**
     * The groups a pass would keep in their bare form, by the index of their first block. A pass writes its group bare
     * and keeps that form where it reads back as the group and the lint step (C2-W-146) asks for no pair or caret escape.
     * A group settles so where its blocks are `plain()`, its text takes no pair escape and holds no caret, and one
     * read-back of a whole form gives, inside the group's own bytes, blocks that print as the group's (the first equality
     * of a pass's `writerEqual`). That form is the local write where it writes the group as the bare form does: its
     * escapes elsewhere keep a neighbor that misreads bare from taking the group in, as for a pass that reads it alone.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param bool $plainWrite Whether the write has no layout and no extensions, whose groups the passes scope themselves.
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $read The read-back of a whole form.
     * @param array{string, array<int, GroupRange>|null, bool} $bareForm The bare form, its groups and whether the local
     *   write stands in for it (`passesBare()`), where only a group without a backslash is known to be spelled bare.
     * @param array{string, array<int, GroupRange>, bool}|null $localForm The local write and its groups, read back in place of
     *   the bare form where known.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The blocks of the passes' mirror of the tree.
     *
     * @return array<int, true>
     */
    private function bareSettledGroups(
        AstNode $tree,
        bool $plainWrite,
        Closure $read,
        array $bareForm,
        ?array $localForm,
        array $nodes,
    ): array {
        [$bare, $ranges, $standIn] = $bareForm;
        $children = $this->nodeRead->childList($tree);
        if ($ranges === null || !$plainWrite || $this->inGroups || !array_is_list($children)) {
            return [];
        }
        $paired = [];
        foreach (array_keys(Text::treePairOpeners($tree, [])) as $path) {
            $paired[(int)explode('/', (string)$path)[2]] = true;
        }
        [$source, $readRanges] = $localForm ?? [$bare, $ranges];
        $readAt = [];
        foreach ($readRanges as $range) {
            $readAt[$range[0]] = $range;
        }
        $candidates = [];
        foreach ($ranges as $range) {
            $form = substr($bare, $range[2], $range[3] - $range[2]);
            $within = $readAt[$range[0]] ?? null;
            if (
                $within !== null && $within[1] === $range[1]
                && substr($source, $within[2], $within[3] - $within[2]) === $form
                && (!$standIn || !str_contains($form, '\\'))
                && $this->settlesBare($children, $range, $form, $paired)
            ) {
                $candidates[] = $within;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $readBlocks = $this->nodeRead->childList($read($source));
        $spans = $this->readBlockSpans($readBlocks);
        if ($spans === null) {
            return [];
        }
        $prints = $this->compare->prints();
        $settled = [];
        $from = 0;
        foreach ($candidates as [$first, $last, $start, $end]) {
            $at = $this->readBlocksWithin($spans, $start, $end, $last - $first + 1, $from);
            if ($at === null) {
                continue;
            }
            for ($i = $first; $i <= $last; $i++) {
                $block = $readBlocks[$at + $i - $first];
                if (!isset($nodes[$i]) || $nodes[$i]->print() !== $prints->printNode($block)) {
                    continue 2;
                }
            }
            $settled[$first] = true;
        }

        return $settled;
    }

    /**
     * Whether the blocks of `range` can keep their bare text `form`: each is `plain()` and outside `paired`, and the text
     * holds no caret the lint step could escape.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array{int, int, int, int, bool} $range
     * @param string $form
     * @param array<int, true> $paired The blocks whose text takes a pair escape (C2-W-146).
     */
    private function settlesBare(array $children, array $range, string $form, array $paired): bool
    {
        if (str_contains($form, '^')) {
            return false;
        }
        for ($i = $range[0]; $i <= $range[1]; $i++) {
            if (isset($paired[$i]) || !isset($children[$i]) || !$this->settlesPlain($children[$i])) {
                return false;
            }
        }

        return true;
    }

    /**
     * `plain()`, or a heading with an id whose content is: the id is written, so the heading reads alone as in the
     * whole form, and it feeds the resolve stage there as the pass's document scope does.
     */
    private function settlesPlain(AstNode $node): bool
    {
        if (!$node instanceof Heading || !$this->nodeRead->hasId($node)) {
            return $this->plain($node);
        }
        foreach ($node->children as $child) {
            if (!$child instanceof AstNode || !$this->plain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The byte span of each read-back block, in order; null where a block has no position.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     *
     * @return list<array{int, int}>|null
     */
    private function readBlockSpans(array $blocks): ?array
    {
        $spans = [];
        foreach ($blocks as $block) {
            $pos = property_exists($block, 'pos') ? $block->pos : null;
            if (!$pos instanceof Position) {
                return null;
            }
            $spans[] = [$pos->startOffset, $pos->endOffset];
        }

        return $spans;
    }

    /**
     * The index of the first of `count` read-back blocks that lie inside the bytes `start` to `end` and are the only
     * ones there, or null where a block crosses either edge or the count differs.
     *
     * @param list<array{int, int}> $spans
     * @param int $count
     * @param int $end
     * @param int $start
     * @param int $skip The first span that can end after `start`; a later call with a later `start` resumes there.
     */
    private function readBlocksWithin(array $spans, int $start, int $end, int $count, int &$skip = 0): ?int
    {
        $at = null;
        for ($index = $skip, $n = count($spans); $index < $n; $index++) {
            [$from, $to] = $spans[$index];
            if ($to <= $start) {
                $skip = $index + 1;

                continue;
            }
            if ($from < $start) {
                return null;
            }
            $at = $index;

            break;
        }
        if ($at === null || !isset($spans[$at + $count - 1]) || $spans[$at + $count - 1][1] > $end) {
            return null;
        }
        $next = $spans[$at + $count] ?? null;

        return $next === null || $next[0] >= $end ? $at : null;
    }
}
