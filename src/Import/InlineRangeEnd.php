<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A ranged comment end and its document-order position.
 *
 * @internal
 */
final readonly class InlineRangeEnd
{
    public function __construct(public int $place, public HtmlNode $node)
    {
    }
}
