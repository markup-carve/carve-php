<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * One entry of `Transforms::defaultAttributes()`: the attributes every node of `$type` gets under its authored ones.
 * Each class is added, the id sets a missing id, and each key-value pair a missing key.
 */
final readonly class DefaultAttributes
{
    public function __construct(public NodeType $type, public Attributes $attrs)
    {
    }
}
