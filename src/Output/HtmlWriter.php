<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Output;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;

/**
 * The `html` target: `Carve::render()` of a tree, with the render options.
 */
final class HtmlWriter implements OutputWriter
{
    public function target(): string
    {
        return 'html';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return Carve::render($tree, $options);
    }
}
