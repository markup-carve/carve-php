<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Math as the Carve render spells it, which the HTML importer reads back as a typed formula.
 *
 * @internal
 */
final class MathRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof Math) {
            return '';
        }
        $value = Sink::escape($node->getLiteral());

        return $node->display
            ? '<span class="math display">\\[' . $value . '\\]</span>'
            : '<span class="math inline">\\(' . $value . '\\)</span>';
    }
}
