<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;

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

    /**
     * The nodes under the node in tree order, without the texts.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function below(): array
    {
        $nodes = [];
        $this->collect($this->node, $nodes);

        return $nodes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function collect(Node $node, array &$nodes): void
    {
        foreach (Support::kids($node) as $child) {
            if (!$child instanceof Text) {
                $nodes[] = $child;
                $this->collect($child, $nodes);
            }
        }
    }
}
