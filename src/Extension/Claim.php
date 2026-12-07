<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;

/**
 * What a matcher receives for the core node it claims (C2-X-007, C2-X-009, C2-X-011).
 */
final class Claim
{
    private ?TypedNodeMap $map = null;

    /**
     * @internal
     *
     * @param string $form `div`, `fence`, `inline` or `leaf`.
     * @param string $name The source name.
     * @param \MarkupCarve\Carve\Node $engineNode The claimed core node. @internal Hosts read `typedNode()`.
     * @param array<string, string> $source The source record (C2-X-024).
     * @param \Closure(\MarkupCarve\Carve\Node): ?string $sourceName The source name of a div in the body. @internal
     * @param \Closure(\MarkupCarve\Carve\Node, string): array<string, string> $divSource The source record of a div.
     * @param array<string, string> $texts The source texts by file, for the positions of `typedNode()`.
     */
    public function __construct(
        public readonly string $form,
        public readonly string $name,
        public readonly Node $engineNode,
        public readonly array $source,
        public readonly Closure $sourceName,
        public readonly Closure $divSource,
        private readonly array $texts = [],
    ) {
    }

    /**
     * The claimed core node.
     */
    public function typedNode(): TypedNode
    {
        $this->map ??= new TypedNodeMap($this->texts, true);

        return $this->map->typed($this->engineNode);
    }

    /**
     * A deep copy of the claimed node, for the fallback of the extension node the transform returns (C2-X-016).
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @return \MarkupCarve\Carve\Node
     */
    public function copyNode(): Node
    {
        return Extensions::copy($this->engineNode);
    }

    /**
     * @internal The engine form of what a transform returns for this claim; the claimed nodes it keeps are copies.
     */
    public function apply(ClaimTransform $transform): ?Node
    {
        if ($transform instanceof EngineTransform) {
            return $transform->transformEngine($this);
        }
        $node = $transform->transform($this);
        if ($node === null) {
            return null;
        }
        $this->map ??= new TypedNodeMap($this->texts, true);

        return $this->map->engineOf($node);
    }
}
