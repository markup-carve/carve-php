<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The tree a layout record belongs to, as its reader needs it: the declared slot order of the extension node a pointer
 * names (C2-X-020), and the type of the node a pointer names (C2-L-058).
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

    /**
     * @param string $path An entry path (C2-L-010).
     *
     * @return \MarkupCarve\Carve\Ast\NodeType|null The type of the node the path names; null where it names none.
     */
    public function nodeType(string $path): ?NodeType;
}
