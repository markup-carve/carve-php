<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Host callbacks get readonly nodes (`MarkupCarve\Carve\Ast`): each is wrapped once, when it is registered, in one the
 * engine calls with its own nodes. Only a callback that declares the internal engine node is kept as it is; the
 * built-in extensions do.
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
     * A renderer or build-time renderer: `(node, RenderHost): string`.
     *
     * @phpstan-return ($callback is null ? null : \Closure)
     */
    public static function renderer(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static function (Node $node, RenderHost $host) use ($callback): mixed {
            $map = $host->typedMap();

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

        return static fn (Node $node, ExportHost $host): mixed => $callback($host->typedMap()->typed($node), $host);
    }

    /**
     * The exporter a host registered that takes readonly nodes, from the wrapper exporter() made of it; null for an
     * exporter that takes the internal engine node. The readonly exports call it with their own node.
     */
    public static function typedExporter(Closure $exporter): ?Closure
    {
        if (!self::isOwn($exporter)) {
            return null;
        }
        $callback = (new ReflectionFunction($exporter))->getClosureUsedVariables()['callback'] ?? null;

        return $callback instanceof Closure ? $callback : null;
    }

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

    /**
     * A document transform: `(Document): Document`. The changed view is read back into engine nodes.
     *
     * @phpstan-return ($callback is null ? null : \Closure)
     */
    public static function documentTransform(?Closure $callback): ?Closure
    {
        if ($callback === null || !self::takesTypedNode($callback)) {
            return $callback;
        }

        return static function (Node $view) use ($callback): mixed {
            $main = $view->layout['transformSource'] ?? null;
            $map = new TypedNodeMap(is_string($main) ? ['' => $main] + $view->includeSources : []);
            $result = $callback($map->typed($view));
            if (!$result instanceof Document) {
                return $result;
            }
            $engine = $map->engineOf($result);
            if ($engine !== $view) {
                // The root facts a host cannot build: the included sources and the source of the view.
                $engine->includeSources = $view->includeSources;
                $engine->layout += $view->layout;
            }

            return $engine;
        };
    }

    /**
     * A matcher transform: `(Claim): ?Node`. The readonly node it returns is read back into an engine node; it reads the
     * claimed node with `Claim::typedNode()`, and the claimed nodes it keeps become copies (C2-X-016).
     *
     * @phpstan-return ($callback is null ? null : \Closure)
     */
    public static function transform(?Closure $callback): ?Closure
    {
        if ($callback === null || self::isOwn($callback) || self::onlyEngineNode((new ReflectionFunction($callback))->getReturnType())) {
            return $callback;
        }

        return static function (Claim $claim) use ($callback): mixed {
            $result = $callback($claim);

            return $result instanceof TypedNode ? $claim->engineOf($result) : $result;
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

    /**
     * A return type that admits no readonly node: the engine node, optionally nullable.
     */
    private static function onlyEngineNode(?ReflectionType $type): bool
    {
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $member) {
            $null = $member instanceof ReflectionNamedType && $member->getName() === 'null';
            if (!$null && !self::namesEngineNode($member)) {
                return false;
            }
        }

        return true;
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
