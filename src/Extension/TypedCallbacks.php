<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * The code-block renderer gets readonly nodes (`MarkupCarve\Carve\Ast`): it is wrapped once, when it is registered,
 * in one the engine calls with its own nodes. Only a callback that declares the internal engine node is kept as it is.
 * Renderers, transforms, exporters and document transforms are typed by `NodeRenderer`, `ClaimTransform`,
 * `NodeExporter` and `ViewTransform` instead.
 *
 * @internal
 */
final class TypedCallbacks
{
    /**
     * @var string
     */
    private const ENGINE_NODE = Node::class;

    /**
     * The code-block renderer option: `(node, default HTML): ?string`. The engine passes a map with the source texts third.
     *
     * @phpstan-return ($callback is null ? null : \Closure)
     */
    public static function codeBlockRenderer(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static function (Node $node, string $html, ?TypedNodeMap $map = null) use ($callback): mixed {
            return $callback(($map ?? new TypedNodeMap())->typed($node), $html);
        };
    }

    private static function takesTypedNode(Closure $callback): bool
    {
        if (self::isOwn($callback)) {
            return false;
        }
        $parameter = (new ReflectionFunction($callback))->getParameters()[0] ?? null;

        return $parameter !== null && !self::namesEngineNode($parameter->getType());
    }

    /**
     * A wrapper made here: `with*()` registrations pass the wrapped callbacks in again.
     */
    private static function isOwn(Closure $callback): bool
    {
        return (new ReflectionFunction($callback))->getClosureScopeClass()?->getName() === self::class;
    }

    private static function namesEngineNode(?ReflectionType $type): bool
    {
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $member) {
            if ($member instanceof ReflectionNamedType && !$member->isBuiltin() && is_a($member->getName(), self::ENGINE_NODE, true)) {
                return true;
            }
        }

        return false;
    }
}
