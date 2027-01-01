<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-012, C2-W-088: blocks in a table cell have no spelling, so each write gives their text and reports the cell, by any
 * path. No recovery write of such a tree is free of losses (carve-js `losesCellBlocks`, write-flatten.ts).
 *
 * @internal
 */
final readonly class LostCellBlocks
{
    /**
     * @var string A text `^[` and the start of a pair, each bare or escaped. The recovery can find out that the note rounds have
     *   something to do for such a source, so it still runs.
     */
    private const NOTE_AND_PAIR = '/^(?=.*\^\\\\?\[)(?=.*\[\\\\?\^)/s';

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * Whether `$written` reports a cell of `$tree` whose blocks it wrote as their text.
     */
    public function in(Node $tree, WriteResult $written): bool
    {
        foreach ($written->diagnostics as $entry) {
            $node = $entry->code->value === 'structure-unspellable' && $entry->path !== null
                ? $this->read->at($tree, $entry->path) : null;
            if ($node instanceof TableCell && !$this->isSpelled($node)) {
                return preg_match(self::NOTE_AND_PAIR, $written->source) === 0;
            }
        }

        return false;
    }

    /**
     * Whether a text in a lost node of `$written` starts or ends its block with a blank, which its place as text does not keep.
     */
    public function takeBlanks(Node $tree, WriteResult $written): bool
    {
        foreach ($written->diagnostics as $entry) {
            $node = $entry->path !== null ? $this->read->at($tree, $entry->path) : null;
            if ($node !== null && $this->hasOuterBlank($node)) {
                return true;
            }
        }

        return false;
    }

    private function hasOuterBlank(Node $node): bool
    {
        // A break at an end goes as well, so the blank behind it is at the end then.
        $children = array_values(array_filter(
            $this->read->childList($node),
            static fn (Node $child): bool => !$child instanceof SoftBreak && !$child instanceof HardBreak,
        ));
        $first = $children[0] ?? null;
        $last = $children[count($children) - 1] ?? null;
        if ($first instanceof Text && ltrim($first->value) !== $first->value) {
            return true;
        }
        if ($last instanceof Text && rtrim($last->value) !== $last->value) {
            return true;
        }
        foreach ($children as $child) {
            if ($child instanceof Comment || $this->hasOuterBlank($child)) {
                return true;
            }
        }

        return false;
    }

    private function isSpelled(TableCell $cell): bool
    {
        $blocks = array_values($this->read->childList($cell));

        return $blocks === [] || (count($blocks) === 1 && $blocks[0] instanceof CellParagraph);
    }
}
