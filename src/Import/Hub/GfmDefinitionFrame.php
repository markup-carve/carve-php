<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Import\HtmlNode;

/**
 * One open carried definition list and its current description, if any.
 *
 * @internal
 */
final class GfmDefinitionFrame
{
    public ?HtmlNode $description = null;

    public function __construct(public HtmlNode $list)
    {
    }
}
