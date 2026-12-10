<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PHPStan\Fixture;

use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Writer\NodeRead;

function computed(Node $node, string $field): ?string
{
    $value = $node->{$field} ?? null;

    return is_string($value) ? $value : null;
}

function cast(Node $node): int
{
    return count((array)$node);
}

function walk(Text $node): int
{
    $count = 0;
    foreach ($node as $value) {
        $count += $value === null ? 0 : 1;
    }

    return $count + count(get_object_vars($node));
}

function checked(Text $node): bool
{
    return is_string($node->value ?? null);
}

/**
 * @param \MarkupCarve\Carve\Ast\Node $node
 * @param \MarkupCarve\Carve\Writer\NodeRead $read
 * @param array<string, mixed> $array
 * @param string $field
 */
function allowed(Node $node, NodeRead $read, array $array, string $field): ?string
{
    $fields = $read->fields($node);
    $fromArray = is_string($array[$field] ?? null) ? $array[$field] : null;

    return $read->string($node, $field) ?? $read->stringOf($fields[$field] ?? null) ?? $fromArray;
}
