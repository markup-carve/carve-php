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
     * The cells of each changed row, marks added, by row path; empty where no table needs a mark.
     *
     * @var array<string, array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>>
     */
    public readonly array $rows;

    /**
     * The cells whose row span no mark spells.
     *
     * @var list<string>
     */
    public readonly array $unspelled;

    /**
     * The paths of the changed rows and of every node above them.
     *
     * @var array<string, true>
     */
    private readonly array $holders;

    /**
     * The views of each marked row's cells, by row path, made on first use.
     *
     * @var array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private array $views = [];

    public function __construct(NodeRead $read, ReadonlyNode $tree)
    {
        $rows = [];
        $unspelled = [];
        $pending = [[$tree, '']];
        while (($entry = array_pop($pending)) !== null) {
            [$node, $path] = $entry;
            if ($node instanceof Table) {
                $marks = SpanMarks::of($read, $node, $path);
                $rows += $marks->rows ?? [];
                array_push($unspelled, ...($marks->unspelled ?? []));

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
        $this->rows = $rows;
        $this->unspelled = $unspelled;
        $holders = $rows === [] ? [] : ['' => true];
        foreach (array_keys($rows) as $row) {
            for ($path = (string)$row; $path !== '' && !isset($holders[$path]); $path = substr($path, 0, (int)strrpos($path, '/'))) {
                $holders[$path] = true;
            }
        }

        $this->holders = $holders;
    }

    /**
     * The views `keep()` stored for the row at `path`.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    public function views(string $path): ?array
    {
        return $this->views[$path] ?? null;
    }

    /**
     * @param string $path
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $views
     */
    public function keep(string $path, array $views): void
    {
        $this->views[$path] = $views;
    }

    /**
     * Whether the node at `path` is a changed row or holds one.
     */
    public function holds(string $path): bool
    {
        return isset($this->holders[$path]);
    }
}
