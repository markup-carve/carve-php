<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics\Fixture;

use ArrayObject;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * A document root that counts how often a path walk reads its children.
 */
final readonly class CountingRoot extends Node
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $kids
     * @param \ArrayObject<string, int> $reads
     */
    public function __construct(private array $kids, private ArrayObject $reads)
    {
    }

    public function type(): NodeType
    {
        return NodeType::Document;
    }

    public function nodeId(): ?string
    {
        return null;
    }

    public function __isset(string $name): bool
    {
        return $name === 'children';
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    public function __get(string $name): ?array
    {
        if ($name !== 'children') {
            return null;
        }
        $this->reads['children'] = ($this->reads['children'] ?? 0) + 1;

        return $this->kids;
    }
}
