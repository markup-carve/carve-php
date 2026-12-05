<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Internal engine type.
 *
 * @internal
 */
final class MarkdownDialectRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof MarkdownDialectFence) {
            return '<div data-carve-import-fence="' . Sink::escape($node->line) . '"></div>';
        }
        if ($node instanceof MarkdownDialectAttributeLine) {
            return '<div data-carve-import-attrs="' . Sink::escape($node->payload) . '" data-carve-import-line="'
                . (string)$node->getStartLine() . '"></div>';
        }

        return $node instanceof MarkdownDialectInline ? $node->html : '';
    }
}
