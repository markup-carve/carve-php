<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node;

/**
 * The included files a node of a view was read from, innermost first (C2-N-054): a reference reads the definitions
 * of its own file before those of the files further out.
 *
 * @internal
 */
interface IncludeScope
{
    /**
     * @return list<string>
     */
    public function chain(Node $node): array;
}
