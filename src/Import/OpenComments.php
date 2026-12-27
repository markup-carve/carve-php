<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Extension\View\ViewRewrite;

/**
 * Ends each comment that no later raw HTML of the document closes in the node that opens it.
 *
 * @internal
 */
final class OpenComments
{
    /**
     * How many of the nodes that the walk has still to visit can close a comment.
     */
    private int $closing;

    /**
     * @param list<string> $raw The raw HTML of the document.
     */
    public function __construct(array $raw)
    {
        $this->closing = count(array_filter($raw, static fn (string $html): bool => str_contains($html, '-->')));
    }

    public function close(Document $document): Document
    {
        return ViewRewrite::document($document, $this->closed(...), false);
    }

    private function closed(Node $node): RawBlock|RawInline|null
    {
        if ((!$node instanceof RawBlock && !$node instanceof RawInline) || $node->format !== 'html') {
            return null;
        }
        $this->closing -= str_contains($node->value, '-->') ? 1 : 0;

        return $this->closing === 0 && str_contains($node->value, '<!--') ? $node->withValue($node->value . '-->') : null;
    }
}
