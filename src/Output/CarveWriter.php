<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Output;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;

/**
 * The `carve` target: `Carve::write()` of a tree, with `alignTables` and `extensions`.
 */
final class CarveWriter implements OutputWriter
{
    public function target(): string
    {
        return 'carve';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return Carve::write($tree, null, $options);
    }
}
