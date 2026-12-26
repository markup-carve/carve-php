<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use WeakMap;

/**
 * C2-T-020: the include sites of the entries of a readonly tree, from the top-level document inward. The trees are
 * walked once, at the first entry in an included file.
 *
 * @internal
 */
final class IncludeChains
{
    /**
     * The chain of each node inside an expanded include, and of its position, which a rewritten node keeps.
     *
     * @var \WeakMap<object, non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>>|null
     */
    private ?WeakMap $chains = null;

    /**
     * The chain of the first reach of each place, for a node a transform built again.
     *
     * @var array<string, non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>>
     */
    private array $places = [];

    /**
     * The chain of the first reach of each file, for a node that no tree holds.
     *
     * @var array<string, non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>>
     */
    private array $files = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private readonly array $roots;

    /**
     * @param \MarkupCarve\Carve\Ast\Node ...$roots Where more than one tree holds a node, the first gives its chain.
     */
    public function __construct(Node ...$roots)
    {
        $this->roots = array_values($roots);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param string|null $file The file the entry names; an entry of the top-level document has no chain.
     *
     * @return non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null
     */
    public function of(?Node $node, ?string $file): ?array
    {
        if ($file === null) {
            return null;
        }
        $chains = $this->chains ??= $this->collect();
        $position = $this->position($node);

        return ($node === null ? null : $chains[$node] ?? null)
            ?? ($position === null ? null : $chains[$position] ?? null)
            ?? ($position === null ? null : $this->places[$this->place($position)] ?? null)
            ?? $this->files[$file]
            ?? null;
    }

    /**
     * @return \WeakMap<object, non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>>
     */
    private function collect(): WeakMap
    {
        /** @var \WeakMap<object, non-empty-list<\MarkupCarve\Carve\Diagnostics\IncludeSite>> $chains */
        $chains = new WeakMap();
        foreach ($this->roots as $root) {
            $walker = new NodeWalker($root);
            $stack = [[$root, []]];
            while ($stack !== []) {
                [$node, $sites] = array_pop($stack);
                $position = $this->position($node);
                if ($sites !== []) {
                    $chains[$node] ??= $sites;
                    if ($position !== null) {
                        $chains[$position] ??= $sites;
                        $this->places[$this->place($position)] ??= $sites;
                    }
                }
                if ($node instanceof IncludeNode && $position !== null) {
                    $sites[] = new IncludeSite($position->file, new ByteRange($position->startOffset, $position->endOffset));
                    if ($node->file !== null) {
                        $this->files[$node->file] ??= $sites;
                    }
                }
                foreach (array_reverse($walker->children($node)) as $child) {
                    $stack[] = [$child, $sites];
                }
            }
        }

        return $chains;
    }

    private function place(Position $position): string
    {
        return $position->startOffset . ':' . $position->endOffset . ':' . $position->file;
    }

    private function position(?Node $node): ?Position
    {
        $position = $node !== null && property_exists($node, 'pos') ? $node->pos : null;

        return $position instanceof Position ? $position : null;
    }
}
