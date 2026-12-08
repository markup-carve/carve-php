<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * The properties of a generated node class whose declared type admits a node or a list, in declaration order with
 * `children` last, as the decoded array form keys them.
 *
 * @internal
 */
final class NodeFields
{
    /**
     * @var array<class-string, array<int, string>>
     */
    private static array $classes = [];

    /**
     * @return array<int, string>
     */
    public static function nodes(Node $node): array
    {
        return self::$classes[$node::class] ??= self::classify(new ReflectionClass($node));
    }

    /**
     * @param \ReflectionClass<\MarkupCarve\Carve\Ast\Node> $class
     *
     * @return array<int, string>
     */
    private static function classify(ReflectionClass $class): array
    {
        $names = [];
        $children = false;
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || !self::holdsNodes($property->getType())) {
                continue;
            }
            if ($property->getName() === 'children') {
                $children = true;
            } else {
                $names[] = $property->getName();
            }
        }
        if ($children) {
            $names[] = 'children';
        }

        return $names;
    }

    private static function holdsNodes(?ReflectionType $type): bool
    {
        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if (!$one instanceof ReflectionNamedType) {
                return true;
            }
            $name = $one->getName();
            if (in_array($name, ['array', 'mixed', 'object'], true) || is_a($name, Node::class, true)) {
                return true;
            }
        }

        return false;
    }
}
