<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\Document;

/**
 * C2-X-053 to C2-X-055: a named host pass over the resolved render view; it returns the view, changed or not.
 */
interface ViewTransform
{
    public function transform(Document $view): Document;
}
