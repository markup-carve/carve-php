<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class GfmAbbreviationRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $source = $node instanceof GfmAbbreviation ? GfmAbbreviationExpansion::normalize($node->source) : '';

        return '<template data-carve-abbreviations>' . Sink::escape($source) . '</template>';
    }
}
