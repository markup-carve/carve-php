<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use ArrayObject;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * An inline node that records each question for its type, so a test can count how often a walk comes to it.
 */
final readonly class CountedNode extends Node implements InlineContent
{
    /**
     * @param \ArrayObject<int, int> $reads One entry for each question, shared by the nodes of a test.
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    public function __construct(private ArrayObject $reads, public array $children = [])
    {
        parent::__construct(null);
    }

    public function type(): NodeType
    {
        $this->reads->append(1);

        return NodeType::SmallCaps;
    }
}
