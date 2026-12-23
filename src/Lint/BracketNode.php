<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;

/**
 * A node as the bracket scan sees it.
 *
 * @internal
 */
final readonly class BracketNode
{
    public function __construct(private Node $node)
    {
    }

    /**
     * Whether no bracket of the node pairs outside it. C2-I-072: a shortcut reference is a pair that a label behind it
     * would take.
     */
    public function isClosed(): bool
    {
        return in_array($this->node->type()->value, LabelComments::CLOSED, true)
            && !(($this->node instanceof Link || $this->node instanceof Image) && $this->node->refForm === RefForm::Shortcut);
    }
}
