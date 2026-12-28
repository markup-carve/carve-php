<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;

/**
 * The claim site of the engine claim pass: the readonly form of the claimed engine node, read on first use, and the
 * engine form of what the transform returns.
 *
 * @internal
 */
final class EngineClaimSite implements ClaimSite, GivenNodes
{
    private ?TypedNodeMap $map = null;

    /**
     * @param \MarkupCarve\Carve\Node $claimed
     * @param array<string, string> $texts The source texts by file, for the positions of the readonly nodes.
     * @param \MarkupCarve\Carve\Json\TreeEncoder $encoder Shared by the claims of one pass, so each text's line starts
     *   are read once.
     * @param \Closure(\MarkupCarve\Carve\Node, string): \MarkupCarve\Carve\Ast\Value\BlockExtensionSource $divSource
     */
    public function __construct(
        private readonly Node $claimed,
        private readonly array $texts,
        private readonly TreeEncoder $encoder,
        private readonly Closure $divSource,
    ) {
    }

    public function node(): TypedNode
    {
        return $this->map()->typed($this->claimed);
    }

    public function divName(TypedNode $div): ?string
    {
        return $this->map()->engineNode($div)->sourceName;
    }

    public function divSource(TypedNode $div, string $name): BlockExtensionSource
    {
        return ($this->divSource)($this->map()->engineNode($div), $name);
    }

    public function holds(TypedNode $node): bool
    {
        return $this->map()->mapped($node) !== null;
    }

    /**
     * The engine form of a node the transform returned; the claimed nodes it keeps are copies.
     */
    public function engineOf(TypedNode $node): Node
    {
        return $this->map()->engineOf($node);
    }

    /**
     * Pairs the readonly node a replayed transform got with the claimed node, so the nodes its result keeps are the
     * engine's own.
     */
    public function adopt(TypedNode $typed): void
    {
        $this->map()->adopt($typed, $this->claimed);
    }

    private function map(): TypedNodeMap
    {
        return $this->map ??= new TypedNodeMap($this->texts, true, $this->encoder);
    }
}
