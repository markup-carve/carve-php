<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;

/**
 * Internal parse facts owned by one readonly document. Copies start with a fresh context.
 *
 * @internal
 */
final class DocumentContext
{
    public ?ParseOrigin $origin = null;

    public ?HeadingIds $resolvedHeadingIds = null;

    public ?Node $engineTree = null;
}
