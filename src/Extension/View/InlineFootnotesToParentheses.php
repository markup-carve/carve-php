<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use LogicException;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * `Transforms::inlineFootnotesToParentheses()`: each inline footnote as its content in parentheses after a space.
 *
 * @internal
 */
final readonly class InlineFootnotesToParentheses implements ViewTransform
{
    public function transform(Document $view): Document
    {
        return (new ChildListRewriter($this->edited(...), [ChildSlot::Fallback]))->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edited(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!$node instanceof InlineFootnote) {
                $out[] = $node;

                continue;
            }
            $out[] = new Text(' (');
            foreach ($node->children as $child) {
                $out[] = $child instanceof Node ? $child : throw new LogicException('A footnote holds a value that is no node');
            }
            $out[] = new Text(')');
        }

        return $out;
    }
}
