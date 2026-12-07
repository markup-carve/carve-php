<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;

/**
 * A built-in transform that still builds engine nodes; the engine claim pass calls it directly.
 *
 * @internal Goes when the built-in transforms build readonly nodes (#6658, stage X1).
 */
final readonly class EngineTransform implements ClaimTransform
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Extension\Claim): (\MarkupCarve\Carve\Node|null) $engine
     */
    public function __construct(private Closure $engine)
    {
    }

    public function transform(Claim $claim): ?TypedNode
    {
        $node = $this->transformEngine($claim);

        return $node === null ? null : (new TypedNodeMap())->typed($node);
    }

    public function transformEngine(Claim $claim): ?Node
    {
        return ($this->engine)($claim);
    }
}
