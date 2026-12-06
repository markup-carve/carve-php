<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Host callbacks that declare readonly nodes (`MarkupCarve\Carve\Ast`) get them: each such callback is wrapped once,
 * when it is registered, in one the engine calls with its own nodes. A callback that declares engine nodes, or none,
 * is kept as it is.
 *
 * @internal
 */
final class TypedCallbacks
{
    /**
     * @var string
     */
    private const AST = 'MarkupCarve\\Carve\\Ast\\';

    /**
     * A renderer or build-time renderer: `(node, RenderHost): string`.
     */
    public static function renderer(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static function (Node $node, RenderHost $host) use ($callback): mixed {
            $map = new TypedNodeMap();

            return $callback($map->typed($node), $host->forTyped($map));
        };
    }

    /**
     * An exporter: `(node, ExportHost): string`.
     */
    public static function exporter(Closure $callback): Closure
    {
        if (!self::takesTypedNode($callback)) {
            return $callback;
        }

        return static fn (Node $node, ExportHost $host): mixed => $callback((new TypedNodeMap())->typed($node), $host);
    }

    /**
     * The code-block renderer option: `(node, default HTML): ?string`.
     */
    public static function codeBlockRenderer(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static fn (Node $node, string $html): mixed => $callback((new TypedNodeMap())->typed($node), $html);
    }

    /**
     * A document transform: `(Document): Document`. The changed view is read back into engine nodes.
     */
    public static function documentTransform(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static function (Node $view) use ($callback): mixed {
            $result = $callback((new TypedNodeMap())->typed($view));

            return $result instanceof Document ? TypedTree::toInternal($result) : $result;
        };
    }

    /**
     * A matcher transform: `(Claim): ?Node`. A transform that returns a readonly node gets it read back into an engine
     * node; it reads the claimed node with `Claim::typedNode()`.
     */
    public static function transform(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::returnsTypedNode($callback)) {
            return $callback;
        }

        return static function (Claim $claim) use ($callback): mixed {
            $result = $callback($claim);

            return $result instanceof TypedNode ? TypedTree::toInternal($result) : $result;
        };
    }

    private static function takesTypedNode(Closure $callback): bool
    {
        $parameter = (new ReflectionFunction($callback))->getParameters()[0] ?? null;

        return $parameter !== null && self::namesAst($parameter->getType());
    }

    private static function returnsTypedNode(Closure $callback): bool
    {
        return self::namesAst((new ReflectionFunction($callback))->getReturnType());
    }

    private static function namesAst(?ReflectionType $type): bool
    {
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $member) {
            if ($member instanceof ReflectionNamedType && str_starts_with($member->getName(), self::AST)) {
                return true;
            }
        }

        return false;
    }
}
