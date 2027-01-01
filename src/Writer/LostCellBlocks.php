<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\TableCell;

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

    private function isSpelled(TableCell $cell): bool
    {
        $blocks = array_values($this->read->childList($cell));

        return $blocks === [] || (count($blocks) === 1 && $blocks[0] instanceof CellParagraph);
    }
}
