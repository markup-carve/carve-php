<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\SpanMarks;

/**
 * C2-W-145 in the passes: the rows of a supplied tree whose span counts no mark cell covers, with the marks the table
 * writer adds, as carve-js `addSpanMarks` puts them in the tree for the whole write. The passes compare these rows, and
 * print the nodes that hold them, with the marks; an added mark keeps the path of its covering cell, so a loss on it
 * names the supplied tree.
 *
 * @internal
 */
final class SpanMarkRows
{
    /**
     * @param array<string, array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>> $rows The cells of each changed
     *   row, marks added, by row path.
     * @param array<string, true> $holders The paths of the changed rows and of every node above them.
     */
    private function __construct(public readonly array $rows, private readonly array $holders)
    {
    }

    /**
     * The marked rows of `tree`, or null where no table needs a mark.
     */
    public static function of(NodeRead $read, ReadonlyNode $tree): ?self
    {
        $rows = [];
        $pending = [[$tree, '']];
        while (($entry = array_pop($pending)) !== null) {
            [$node, $path] = $entry;
            if ($node instanceof Table) {
                $rows += SpanMarks::of($read, $node, $path)?->rows ?? [];

                continue;
            }
            foreach ($read->walkedValues($node) as $name => $field) {
                if ($field instanceof ReadonlyNode) {
                    $pending[] = [$field, "{$path}/{$name}"];
                } elseif (is_array($field)) {
                    foreach ($field as $at => $child) {
                        if ($child instanceof ReadonlyNode) {
                            $pending[] = [$child, "{$path}/{$name}/{$at}"];
                        }
                    }
                }
            }
        }
        if ($rows === []) {
            return null;
        }
        $holders = ['' => true];
        foreach (array_keys($rows) as $row) {
            for ($path = (string)$row; $path !== '' && !isset($holders[$path]); $path = substr($path, 0, (int)strrpos($path, '/'))) {
                $holders[$path] = true;
            }
        }

        return new self($rows, $holders);
    }

    /**
     * Whether the node at `path` is a changed row or holds one.
     */
    public function holds(string $path): bool
    {
        return isset($this->holders[$path]);
    }
}
