<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * A supplied paragraph whose empty line is the only source it can write.
 *
 * @internal
 */
final class PlainEmptyParagraph
{
    public static function matches(?Node $node): bool
    {
        return $node instanceof Paragraph && $node->attrs === null && $node->caption === null
            && $node->id === null && $node->role === null && $node->metadata === null
            && $node->lang === null && $node->dir === null
            && count($node->children) === 1 && $node->children[0] instanceof Text && $node->children[0]->value === '';
    }
}
