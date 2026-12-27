<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * The table rows that the source of a tree holds, in document order. An include is one line of it.
 *
 * @internal
 */
final class HeldRows
{
    /**
     * @var array<int, \MarkupCarve\Carve\Writer\HeldRow>
     */
    public array $rows = [];

    public function __construct(private readonly NodeRead $read, Document $tree)
    {
        $this->collect($tree, '', null, '');
    }

    private function collect(Node $node, string $path, ?Table $table, string $tablePath): void
    {
        if ($node instanceof IncludeNode) {
            return;
        }
        if ($node instanceof TableRow && $table !== null) {
            $this->rows[] = new HeldRow($node, $path, $table, $tablePath);
        }
        if ($node instanceof Table) {
            [$table, $tablePath] = [$node, $path];
        }
        foreach ($this->read->walkedValues($node) as $field => $value) {
            foreach ($value instanceof Node ? ['' => $value] : (array)$value as $at => $child) {
                if ($child instanceof Node) {
                    $this->collect($child, "$path/$field" . ($at === '' ? '' : "/$at"), $table, $tablePath);
                }
            }
        }
    }
}
