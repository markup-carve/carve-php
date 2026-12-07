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
        return (new ChildListRewriter(static function (array $nodes): array {
            $out = [];
            foreach ($nodes as $node) {
                if (!$node instanceof InlineFootnote) {
                    $out[] = $node;

                    continue;
                }
                $out[] = new Text(' (');
                foreach ($node->children as $child) {
                    $out[] = $child instanceof Node ? $child : throw new LogicException('An inline footnote holds a value that is not a node');
                }
                $out[] = new Text(')');
            }

            return $out;
        }, [ChildSlot::Fallback]))->document($view);
    }
}
