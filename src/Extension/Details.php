<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Extension\Output\OutputNode;

/**
 * `::: details "Title"` as a native disclosure (`carve.details`); static mode writes it expanded.
 */
final class Details
{
    public static function bundle(): Bundle
    {
        $render = static function (TypedNode $node, RenderHost $host): OutputNode {
            return TitledDisclosure::disclosure($node, $host, $host->labels->extensions[ClaimName::DETAILS] ?? 'Details');
        };

        return new Bundle([TitledDisclosure::definition('carve.details', 'details', $render, $render)]);
    }
}
