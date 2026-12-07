<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * The declared slot order of the extension node a pointer names (C2-X-020), from the tree a layout record belongs to.
 *
 * @internal
 */
interface DeclaredSlots
{
    /**
     * @param array<string> $segments The escaped segments of the node's pointer, the empty root segment first.
     *
     * @return array<int, string> The slot names in declaration order; empty when the node or its declaration is
     *   unknown.
     */
    public function of(array $segments): array;
}
