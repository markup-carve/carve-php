<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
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
     * The cells above the limit by path: the cell, and the paths of the extensions with a source whose
     * fallback holds it, null in a part of the tree that is never written as a table.
     *
     * @var array<string, array{\MarkupCarve\Carve\Ast\Node\TableCell, list<string>|null}>
     */
    private array $cells = [];

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
        if ($this->mayExceed($read->walkedValues($tree))) {
            $this->find($tree, '', []);
        }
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
            // The report on a joined cell ends in the place of the cell, and its count is lost besides.
            if (isset($fields[$at]) && !ctype_digit($at[-1])) {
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
        foreach ($this->nodes($this->read->walkedValues($node)) as $at => $child) {
            if ($node instanceof TableRow && $child instanceof TableCell && $this->isAbove($node, $child, (int)substr($at, 10))) {
                $this->cells[$path . $at] = [$child, $extensions];
            }
            $this->find($child, $path . $at, match (true) {
                $node instanceof BlockExtension => $this->below($node, $path, $at, $extensions),
                // The source holds the directive of an include, and a cell holds no table.
                $node instanceof IncludeNode, $node instanceof TableCell => null,
                default => $extensions,
            });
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

    private function isAbove(TableRow $row, TableCell $cell, int $at): bool
    {
        return $cell->colspan > $this->read->writtenColspan($row->children, $at);
    }

    /**
     * Whether a cell in `$values`, at any depth, may be above the limit. Few trees hold one, so the paths wait for it.
     *
     * @param array<DecodedValue> $values
     */
    private function mayExceed(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof Text) {
                continue;
            }
            if ($value instanceof TableCell && $value->colspan !== null && $value->colspan > $this->read->writtenColspan([$value], 0)) {
                return true;
            }
            $below = match (true) {
                $value instanceof Node => $this->read->walkedValues($value),
                $value instanceof NodeSlots => $value->items,
                default => $value,
            };
            if (is_array($below) && $this->mayExceed($below)) {
                return true;
            }
        }

        return false;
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
        $changed = $this->read->withEachNode($node, $this->limited(...));
        if (!$node instanceof TableRow) {
            return $changed;
        }
        $row = $changed instanceof TableRow ? $changed : $node;
        $cells = $row->children;
        foreach ($cells as $at => $cell) {
            if ($cell instanceof TableCell && $this->isAbove($node, $cell, $at)) {
                $cells[$at] = $cell->withColspan($this->read->writtenColspan($cells, $at));
            }
        }

        return $cells === $node->children ? null : $row->withChildren($cells);
    }
}
