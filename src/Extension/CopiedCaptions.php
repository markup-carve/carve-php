<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\NodeWalker;
use WeakMap;
use function count;

/**
 * The captions of expanded includes, which their expansions hold a copy of: the engine claims only the copy.
 *
 * @internal
 */
final readonly class CopiedCaptions
{
    /**
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    public function of(Document $doc): ?WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true> $copied */
        $copied = new WeakMap();
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof IncludeNode && $node->children !== null && $node->caption !== null) {
                $copied[$node->caption] = true;
            }
        }

        return count($copied) === 0 ? null : $copied;
    }
}
