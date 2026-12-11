<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use function is_array;

/**
 * C2-N-083: the includes of a readonly tree in tree order, each with the file it was read from.
 *
 * @internal
 */
final class TypedDependencies
{
    /**
     * @var array<int, \MarkupCarve\Carve\Include\IncludeDependency>
     */
    private array $out = [];

    private bool $ranges = false;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param string|null $from The file the tree was read from.
     * @param bool $ranges Whether a dependency whose node has a position gets its range.
     *
     * @return array<int, \MarkupCarve\Carve\Include\IncludeDependency>
     */
    public function of(Node $root, ?string $from, bool $ranges = false): array
    {
        $this->out = [];
        $this->ranges = $ranges;
        $this->visit($root, $from);

        return $this->out;
    }

    private function visit(Node $node, ?string $from): void
    {
        if ($node instanceof IncludeNode) {
            $pos = $this->ranges ? $node->pos : null;
            $range = $pos === null ? null : new ByteRange($pos->startOffset, $pos->endOffset);
            $this->out[] = new IncludeDependency($node->path, $from, $node->file, $node->file !== null, $range);
            $from = $node->file ?? $from;
        }
        $children = get_object_vars($node)['children'] ?? null;
        if (!is_array($children)) {
            return;
        }
        foreach ($children as $child) {
            // Text and soft breaks, most of a tree, hold nothing.
            if ($child instanceof Node && !$child instanceof Text && !$child instanceof SoftBreak) {
                $this->visit($child, $from);
            }
        }
    }
}
