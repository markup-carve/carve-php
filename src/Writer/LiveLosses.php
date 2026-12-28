<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * Where a write reports losses: whole nodes, and fields of a node.
 *
 * @internal
 */
final class LiveLosses
{
    /**
     * @var array<int, array<string, true>> The reported paths of each node, by its object id.
     */
    private array $nodes = [];

    /**
     * @var array<int, int>|null How often each node stands in the tree, by its object id.
     */
    private ?array $places = null;

    /**
     * @var array<int, array<string, true>> The fields of a node, each by its first step.
     */
    private array $fields = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(private readonly Document $tree, array $diagnostics)
    {
        foreach ($diagnostics as $diagnostic) {
            $this->add($tree, $diagnostic);
        }
    }

    public function hasNode(Node $node): bool
    {
        return isset($this->nodes[spl_object_id($node)]);
    }

    /**
     * Whether a report names each place of `$node`. A tree can hold one object twice.
     */
    public function hasEach(Node $node): bool
    {
        $id = spl_object_id($node);
        $this->places ??= array_count_values(array_map(spl_object_id(...), (new NodeWalker($this->tree))->all()));

        return ($this->places[$id] ?? 0) <= count($this->nodes[$id] ?? []);
    }

    /**
     * Whether a report names the title of `$node`, or for another slot a field beside its title, children and attributes.
     */
    public function hasSlot(Node $node, bool $isTitle): bool
    {
        $fields = $this->fields[spl_object_id($node)] ?? [];

        return $isTitle ? isset($fields['title']) : array_diff_key($fields, ['title' => true, 'children' => true, 'attrs' => true]) !== [];
    }

    private function add(Document $tree, Diagnostic $diagnostic): void
    {
        $at = $tree;
        $host = $tree;
        $field = null;
        foreach (array_slice(explode('/', (string)$diagnostic->path), 1) as $step) {
            if (is_object($at)) {
                $at = $at->{$step} ?? null;
            } else {
                $at = is_array($at) ? $at[$step] ?? null : null;
            }
            if ($at instanceof Node) {
                $host = $at;
                $field = null;
            } else {
                $field ??= $step;
            }
        }
        if ($field !== null) {
            $this->fields[spl_object_id($host)][$field] = true;
        } elseif ($host !== $tree) {
            // A loss of the whole document tells nothing about one slot.
            $this->nodes[spl_object_id($host)][(string)$diagnostic->path] = true;
        }
    }
}
