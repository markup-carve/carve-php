<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Exporters, document transforms and the code-block renderer get readonly nodes (`MarkupCarve\Carve\Ast`): each is
 * wrapped once, when it is registered, in one the engine calls with its own nodes. Only a callback that declares the
 * internal engine node is kept as it is; the built-in extensions do. Renderers and transforms are typed by
 * `NodeRenderer` and `ClaimTransform` instead.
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
