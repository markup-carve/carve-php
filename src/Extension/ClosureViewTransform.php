<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;

/**
 * A host closure `(Document): Document` as a view transform.
 *
 * @internal
 */
final readonly class ClosureViewTransform implements ViewTransform
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Ast\Node\Document $callback
     */
    public function __construct(private Closure $callback)
    {
    }

    public function transform(Document $view): Document
    {
        return ($this->callback)($view);
    }
}
