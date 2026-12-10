<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-088: the groups of the bare form that the Stage B passes leave as they are, so the passes skip them.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteBareSettledGroups
{
    /**
     * The groups a pass would keep in their bare form, by the index of their first block. A pass writes its group bare
     * and keeps that form where it reads back as the group and the lint step (C2-W-146) asks for no pair or caret escape.
     * A group settles so where its blocks are `plain()`, its text takes no pair escape and holds no caret, and the one
     * read-back of the whole bare form gives, inside the group's own bytes, blocks that print as the group's (the first
     * equality of a pass's `writerEqual`).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $bare
     * @param array<int, GroupRange> $ranges
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The blocks of the passes' mirror of the tree.
     *
     * @return array<int, true>
     */
    private function bareSettledGroups(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        string $bare,
        array $ranges,
        array $nodes,
    ): array {
        $children = $this->nodeRead->childList($tree);
        if ($layout !== null || isset($options['extensions']) || $this->inGroups || !array_is_list($children)) {
            return [];
        }
        $paired = [];
        foreach (array_keys(Text::treePairOpeners($tree, [])) as $path) {
            $paired[(int)explode('/', (string)$path)[2]] = true;
        }
        $candidates = [];
        foreach ($ranges as $range) {
            if ($this->settlesBare($children, $range, substr($bare, $range[2], $range[3] - $range[2]), $paired)) {
                $candidates[] = $range;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $read = $this->compare->read($bare, $options);
        $readBlocks = $this->nodeRead->childList($read);
        $spans = $this->readBlockSpans($readBlocks);
        if ($spans === null) {
            return [];
        }
        $prints = $this->compare->prints();
        $settled = [];
        foreach ($candidates as [$first, $last, $start, $end]) {
            $at = $this->readBlocksWithin($spans, $start, $end, $last - $first + 1);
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
     * @param GroupRange $range
     * @param string $form
     * @param array<int, true> $paired The blocks whose text takes a pair escape (C2-W-146).
     */
    private function settlesBare(array $children, array $range, string $form, array $paired): bool
    {
        if (str_contains($form, '^')) {
            return false;
        }
        for ($i = $range[0]; $i <= $range[1]; $i++) {
            if (isset($paired[$i]) || !isset($children[$i]) || !$this->plain($children[$i])) {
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
     */
    private function readBlocksWithin(array $spans, int $start, int $end, int $count): ?int
    {
        $at = null;
        foreach ($spans as $index => [$from, $to]) {
            if ($to <= $start) {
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
