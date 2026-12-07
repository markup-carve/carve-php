<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedTree;
use UnexpectedValueException;

/**
 * A built-in document transform that still edits engine nodes; the engine render pipeline calls it directly.
 *
 * @internal Goes when the built-in transforms edit readonly nodes (#6658, stage X2).
 */
final readonly class EngineViewTransform implements ViewTransform
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Node): \MarkupCarve\Carve\Node $engine Kept as written: `CopyLedger` trusts a
     *   closure by the file of its code.
     */
    public function __construct(public Closure $engine)
    {
    }

    public function transform(Document $view): Document
    {
        $result = (new TypedNodeMap())->typed(($this->engine)(TypedTree::toInternal($view)));
        if (!$result instanceof Document) {
            throw new UnexpectedValueException('document transform did not return a document');
        }

        return $result;
    }
}
