<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

/**
 * C2-W-145: a `colspan` that no mark cell gives is written as at most 1,000 columns. The writer reads the limited tree, so
 * nothing it builds grows with the supplied count.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SpanLimit
{
    /**
     * `written_colspan` of `data/limits.json`.
     *
     * @var int
     */
    private const COLUMNS = 1000;

    /**
     * The cells above the limit by path: the cell, and the paths of the extensions with a source whose
     * fallback holds it, null in a part of an extension that is never written.
     *
     * @var array<string, array{\MarkupCarve\Carve\Ast\Node\TableCell, list<string>|null}>
     */
    private array $cells = [];

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
        $this->find($tree, '', []);
    }

    /**
     * The tree with each count at the limit, null where none is above it.
     */
    public function tree(): ?Document
    {
        $tree = $this->cells === [] ? null : $this->read->withEachNode($this->tree, $this->limited(...));

        return $tree instanceof Document ? $tree : null;
    }

    /**
     * The write of `tree()` with a report for each count.
     */
    public function reported(WriteResult $written): WriteResult
    {
        if ($this->cells === []) {
            return $written;
        }
        $entries = new LossEntry();
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $lost[$entry->code->value][(string)$entry->path] = true;
        }
        $fields = $lost['field-unspellable'] ?? [];
        $nodes = $lost['structure-unspellable'] ?? [];
        $counts = [];
        foreach ($this->cells as $path => [$cell, $extensions]) {
            // A fallback is written only where the source of its extension is lost, and a lost field covers what it holds.
            if ($extensions !== null && array_diff_key(array_flip($extensions), $nodes) === [] && !$this->isBelow($path, $fields)) {
                $counts[] = $entries->field($cell, $path, 'colspan');
            }
        }

        return new WriteResult($written->source, EntryOrder::sort($this->tree, [...$counts, ...$written->diagnostics]));
    }

    /**
     * @param string $path The path of a cell.
     * @param array<string, true> $fields
     */
    private function isBelow(string $path, array $fields): bool
    {
        // The cell itself may have its own report on the count.
        for ($at = $path . '/colspan'; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($fields[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param list<string>|null $extensions
     */
    private function find(Node $node, string $path, ?array $extensions): void
    {
        if ($node instanceof TableRow) {
            $this->findInRow($node, $path, $extensions);

            return;
        }
        foreach ($this->nodes($this->read->walkedValues($node)) as $at => $child) {
            $this->find($child, $path . $at, $node instanceof BlockExtension ? $this->below($node, $path, $at, $extensions) : $extensions);
        }
    }

    /**
     * The extensions of a node at `$at` in `$extension`. Of an extension the writer writes the source or the fallback.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension $extension
     * @param string $path
     * @param string $at
     * @param list<string>|null $extensions
     *
     * @return list<string>|null
     */
    private function below(BlockExtension $extension, string $path, string $at, ?array $extensions): ?array
    {
        if ($extensions === null || !str_starts_with($at, '/fallback/')) {
            return null;
        }

        return $extension->source === null ? $extensions : [...$extensions, $path];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param string $path
     * @param list<string>|null $extensions
     */
    private function findInRow(TableRow $row, string $path, ?array $extensions): void
    {
        foreach ($row->children as $at => $cell) {
            if ($cell instanceof TableCell && $this->isAbove($row, $cell, $at)) {
                $this->cells[$path . '/children/' . $at] = [$cell, $extensions];
            }
        }
    }

    private function isAbove(TableRow $row, TableCell $cell, int $at): bool
    {
        return $cell->colspan > self::COLUMNS && $cell->colspan > $this->columns($row, $at);
    }

    /**
     * The columns that the cell is written with: its mark cells are nodes of the tree, which the writer keeps.
     */
    private function columns(TableRow $row, int $at): int
    {
        $marked = 1;
        while ($this->read->span($row->children[$at + $marked] ?? null) === TableCellSpan::Colspan->value) {
            $marked++;
        }

        return max(self::COLUMNS, $marked);
    }

    /**
     * The nodes in `$values`, at any depth, by the end of their path. A text holds no table.
     *
     * @param array<DecodedValue> $values
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $values): array
    {
        $nodes = [];
        foreach ($values as $at => $value) {
            if ($value instanceof Node) {
                if (!$value instanceof Text) {
                    $nodes['/' . $at] = $value;
                }

                continue;
            }
            $list = $value instanceof NodeSlots ? $value->items : $value;
            foreach (is_array($list) ? $this->nodes($list) : [] as $below => $node) {
                $nodes['/' . $at . $below] = $node;
            }
        }

        return $nodes;
    }

    /**
     * The node with the limited rows below it, null where it holds none.
     */
    private function limited(Node $node): ?Node
    {
        if (!$node instanceof TableRow) {
            return $this->read->withEachNode($node, $this->limited(...));
        }
        $cells = $node->children;
        foreach ($cells as $at => $cell) {
            if ($cell instanceof TableCell && $this->isAbove($node, $cell, $at)) {
                $cells[$at] = $cell->withColspan($this->columns($node, $at));
            }
        }

        return $cells === $node->children ? null : $node->withChildren($cells);
    }
}
