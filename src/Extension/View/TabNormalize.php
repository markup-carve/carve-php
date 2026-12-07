<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * `Transforms::tabNormalize()`: each tab in code blocks and code spans becomes spaces.
 *
 * @internal
 */
final readonly class TabNormalize implements ViewTransform
{
    public function __construct(private string $spaces)
    {
    }

    public function transform(Document $view): Document
    {
        return (new ChildListRewriter(fn (array $nodes): array => array_map($this->normalized(...), $nodes), [ChildSlot::Fallback]))->document($view);
    }

    private function normalized(Node $node): Node
    {
        if (($node instanceof CodeBlock || $node instanceof Code) && str_contains($node->value, "\t")) {
            return $node->withValue(str_replace("\t", $this->spaces, $node->value));
        }

        return $node;
    }
}
