<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node\Document;
use Throwable;

/**
 * What a document transform gave on the readonly path, for the engine path to use instead of calling the host again
 * when that render falls back after the transform ran.
 *
 * @internal
 */
final readonly class ReplayedViewTransform implements ViewTransform
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $input The view the transform got.
     * @param \MarkupCarve\Carve\Ast\Node\Document|\Throwable $result What it returned or threw.
     */
    public function __construct(public Document $input, private Document|Throwable $result)
    {
    }

    public function transform(Document $view): Document
    {
        if ($this->result instanceof Throwable) {
            throw $this->result;
        }

        return $this->result;
    }
}
