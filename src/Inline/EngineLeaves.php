<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

/**
 * Plain texts and line breaks as engine nodes, for the engine parse until it goes (#6658, stage C2).
 *
 * @internal
 * @implements \MarkupCarve\Carve\Inline\InlineLeaves<\MarkupCarve\Carve\Node>
 */
final class EngineLeaves implements InlineLeaves
{
    /**
     * Blank nodes, cloned: cheaper than a constructor call that derives the kind.
     */
    private Node $text;

    private Node $soft;

    private Node $hard;

    public function __construct()
    {
        $this->text = Node::of(NodeType::Text);
        $this->soft = Node::of(NodeType::SoftBreak);
        $this->hard = Node::of(NodeType::HardBreak);
    }

    public function text(string $value, int $start, int $end): Node
    {
        $node = clone $this->text;
        $node->f = ['value' => $value];
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    public function lineBreak(bool $hard, int $start, int $end): Node
    {
        $node = clone ($hard ? $this->hard : $this->soft);
        $node->start = $start;
        $node->end = $end;

        return $node;
    }
}
