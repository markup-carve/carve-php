<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-L-035, C2-W-117: names each break of a pipe table cell that has no spelling (`CellLosses`). The rounds name only the
 * first difference of a cell.
 *
 * @internal
 */
final class CellBreakLosses
{
    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $found = [];

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    public function with(Node $tree, Node $readback): WriteResult
    {
        $this->blocks($tree, $readback, '');

        return $this->found === [] ? $this->written
            : new WriteResult($this->written->source, [...$this->written->diagnostics, ...$this->found]);
    }

    /**
     * Where a block is missing in the read-back, the places behind it are not those of the tree.
     */
    private function blocks(Node $node, Node $other, string $path): void
    {
        if ($node->type() !== $other->type() || isset($this->lost[$path])) {
            return;
        }
        if ($node instanceof TableCell) {
            $this->cell($node, $other, $path);

            return;
        }
        $children = $this->read->childList($node);
        $read = $this->read->childList($other);
        if (count($children) !== count($read)) {
            return;
        }
        foreach ($children as $at => $child) {
            if ($node instanceof Table || $this->read->childList($child) !== []) {
                $this->blocks($child, $read[$at], $path . '/children/' . $at);
            }
        }
    }

    private function cell(TableCell $cell, Node $other, string $path): void
    {
        $block = $this->read->childList($cell)[0] ?? null;
        $read = $this->read->childList($other)[0] ?? null;
        if ($block === null || $read === null) {
            return;
        }
        // A cell of a block table keeps its breaks.
        if ($this->find($read, '')->hasSoftBreak) {
            return;
        }
        foreach ($this->find($block, $path . '/children/0')->breaks as $at => $kind) {
            if (!isset($this->lost[$at])) {
                $this->found[] = new Diagnostic(
                    new RecordCode('structure-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell a $kind node here",
                    $at,
                );
            }
        }
    }

    private function find(Node $block, string $path): CellLosses
    {
        $losses = new CellLosses($this->read, fn (string $at): bool => isset($this->lost[$at]));
        $losses->find($this->read->childList($block), $path . '/children', false);

        return $losses;
    }
}
