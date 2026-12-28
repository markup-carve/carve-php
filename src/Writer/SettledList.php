<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SoftBreak;

/**
 * A node list of a settled tree with the supplied path of each node. The content of a paragraph that its source splits has
 * a part for each block that it reads as.
 *
 * @internal
 */
final class SettledList
{
    /**
     * @var array<int, array<\MarkupCarve\Carve\Ast\Node>>
     */
    private array $parts = [[]];

    /**
     * @var array<int, array<int, string>>
     */
    private array $supplied = [[]];

    private int $part = 0;

    /**
     * @param string $path The settled path of the list.
     * @param string $blocks That of the list of blocks around it, empty where the list has one part.
     * @param int $index The index of its block in that list.
     */
    public function __construct(
        private readonly string $path,
        private readonly string $blocks = '',
        private readonly int $index = 0,
    ) {
    }

    public function canSplit(): bool
    {
        return $this->blocks !== '';
    }

    /**
     * Whether the part has no node yet.
     */
    public function isAtStart(): bool
    {
        return $this->parts[$this->part] === [];
    }

    /**
     * Whether no part has a node yet.
     */
    public function isEmpty(): bool
    {
        return $this->part === 0 && $this->isAtStart();
    }

    /**
     * Whether the next node starts a line.
     */
    public function isAtLineStart(): bool
    {
        $nodes = $this->parts[$this->part];
        $last = $nodes === [] ? null : $nodes[count($nodes) - 1];

        return $last === null || $last instanceof SoftBreak || $last instanceof HardBreak;
    }

    public function count(): int
    {
        return count($this->parts[$this->part]);
    }

    /**
     * The settled path of the part.
     */
    public function path(): string
    {
        return $this->pathOf($this->part);
    }

    /**
     * The path of the next node.
     */
    public function next(): string
    {
        return $this->path() . '/' . $this->count();
    }

    public function add(Node $node, string $supplied): void
    {
        $this->parts[$this->part][] = $node;
        $this->supplied[$this->part][] = $supplied;
    }

    /**
     * Starts the next part. A blank line in front of all content ends no block.
     */
    public function split(): void
    {
        if (!$this->isAtStart()) {
            $this->part++;
            $this->parts[] = [];
            $this->supplied[] = [];
        }
    }

    /**
     * @return array<int, array<\MarkupCarve\Carve\Ast\Node>> The nodes of each part.
     */
    public function parts(): array
    {
        // Nothing stands behind a blank line at the end.
        return $this->part > 0 && $this->isAtStart() ? array_slice($this->parts, 0, -1) : $this->parts;
    }

    /**
     * @return array<string, array<int, string>> The supplied path of each node by the settled path of its list.
     */
    public function supplied(): array
    {
        $supplied = [];
        foreach (array_keys($this->parts()) as $part) {
            $supplied[$this->pathOf($part)] = $this->supplied[$part];
        }

        return $supplied;
    }

    private function pathOf(int $part): string
    {
        return $part === 0 ? $this->path : $this->blocks . '/' . ($this->index + $part) . '/children';
    }
}
