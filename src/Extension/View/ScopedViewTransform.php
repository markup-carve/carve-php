<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * A built-in transform that reads the include chain of the view's nodes; `transform()` reads a view without includes.
 *
 * @internal
 */
interface ScopedViewTransform extends ViewTransform
{
    public function transformIn(Document $view, ?IncludeScope $scope): Document;
}
