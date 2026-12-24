<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The HTML of one inline node, and the note marks that the ordinary render moves behind the link around it (C2-H-088).
 *
 * @internal
 */
final readonly class InlineHtml
{
    public function __construct(public string $html, public string $notes = '')
    {
    }
}
