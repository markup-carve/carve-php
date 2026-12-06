<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;

/**
 * C2-N-083: the includes of a readonly tree in tree order, each with the file it was read from.
 *
 * @internal
 */
final class TypedDependencies
{
    /**
     * @var array<int, array{path: string, from: string|null, file: string|null, read: bool}>
     */
    private array $out = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param string|null $from The file the tree was read from.
     *
     * @return array<int, array{path: string, from: string|null, file: string|null, read: bool}>
     */
    public function of(Node $root, ?string $from): array
    {
        $this->out = [];
        $this->visit($root, $from);

        return $this->out;
    }

    private function visit(Node $node, ?string $from): void
    {
        if ($node instanceof IncludeNode) {
            $this->out[] = ['path' => $node->path, 'from' => $from, 'file' => $node->file, 'read' => $node->file !== null];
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
