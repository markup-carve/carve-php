<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Prefixes authored inline HTML with a mark, so it stays apart from tags CommonMark generates for links and images.
 *
 * @internal
 */
final class GfmAuthoredHtmlRenderer implements NodeRendererInterface
{
    public string $mark = '';

    public int $count = 0;

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $this->count++;

        return $this->mark . ($node instanceof HtmlInline ? $node->getLiteral() : '');
    }
}
