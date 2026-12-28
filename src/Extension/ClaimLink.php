<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;

/**
 * A claim whose result the claim pass is reading, and the claim whose result holds its node.
 *
 * @internal
 */
final class ClaimLink
{
    /**
     * C2-X-031: a reader refuses more nested qualified extensions than this.
     *
     * @var int
     */
    private const MAX_BUILT = 32;

    /**
     * The claims since the last one of a source node, whose nodes transforms built; at most this many until `$settled`.
     */
    private int $built;

    private bool $settled;

    private readonly self $root;

    /**
     * The keys of the claimable nodes of the source below the outermost claim, read on first use.
     *
     * @var array<string, true>|null
     */
    private ?array $sources = null;

    /**
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     * @param self|null $outer
     * @param int $nesting The levels of the results up to this one (`ResultNesting`).
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys $keys Those of the whole pass.
     *
     * @throws \MarkupCarve\Carve\Extension\EndlessClaim For a chain that never ends.
     */
    public function __construct(
        private readonly Claim $claim,
        private readonly ?self $outer,
        public readonly int $nesting,
        private readonly DiffNodeKeys $keys,
    ) {
        $this->root = $outer === null ? $this : $outer->root;
        $this->built = $outer === null ? 0 : $outer->built + 1;
        $this->settled = $outer === null;
        if ($this->built < self::MAX_BUILT) {
            return;
        }
        $this->settle();
        if ($this->built >= self::MAX_BUILT) {
            throw new EndlessClaim($this->source());
        }
    }

    /**
     * Whether `$claim` is of a node that a claim around it was given, or of a copy of one. C2-X-029 gives such a node
     * the same result without end, so it stays core.
     */
    public function repeats(Claim $claim): bool
    {
        for ($link = $this; $link !== null; $link = $link->outer) {
            if ($link->sameClaim($claim)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$claim` has the same record (C2-X-024) and an equal node (C2-A-161), not from another file.
     */
    public function sameClaim(Claim $claim): bool
    {
        if (
            $this->claim->source->body !== $claim->source->body || $this->claim->form !== $claim->form
            || $this->claim->name !== $claim->name || $this->claim->source != $claim->source
        ) {
            return false;
        }
        $a = $this->claim->typedNode();
        $b = $claim->typedNode();
        $file = $this->positionOf($a);
        $other = $this->positionOf($b);

        return ($file === null || $other === null || $file->file === $other->file) && $this->keys->equal($a, $b);
    }

    public function body(): string
    {
        return $this->claim->source->body;
    }

    private function positionOf(Node $node): ?Position
    {
        assert($node instanceof Div || $node instanceof CodeBlock || $node instanceof InlineExtension || $node instanceof LeafExtension);

        return $node->pos;
    }

    /**
     * Fails the claim of the source around `$claim`, whose own claim is known to fail, if a transform built its node.
     *
     * @throws \MarkupCarve\Carve\Extension\EndlessClaim
     */
    public function refuseBuilt(Claim $claim): void
    {
        $this->settle();
        if (!$this->root->holds($claim->typedNode())) {
            throw new EndlessClaim($this->source());
        }
    }

    /**
     * The last claim up to this one whose node stands in the source.
     */
    private function source(): self
    {
        $link = $this;
        while ($link->built > 0 && $link->outer !== null) {
            $link = $link->outer;
        }

        return $link;
    }

    /**
     * Counts the built nodes up to this one.
     */
    private function settle(): void
    {
        $path = [];
        for ($link = $this; !$link->settled && $link->outer !== null; $link = $link->outer) {
            $path[] = $link;
        }
        $built = $link->built;
        foreach (array_reverse($path) as $next) {
            $built = $this->root->holds($next->claim->typedNode()) ? 0 : $built + 1;
            $next->built = $built;
            $next->settled = true;
        }
    }

    /**
     * Whether `$node` is a node of the source below this claim, or a copy of one. There are finitely many, and none is
     * claimed inside its own result, so claims of them end.
     */
    private function holds(Node $node): bool
    {
        if ($this->sources === null) {
            $this->sources = [];
            $claimed = $this->claim->typedNode();
            foreach ((new NodeWalker($claimed))->walk() as $inside) {
                if (
                    $inside !== $claimed && ($inside instanceof Div || $inside instanceof CodeBlock
                    || $inside instanceof InlineExtension || $inside instanceof LeafExtension)
                ) {
                    $key = $this->keys->identity($inside);
                    $this->sources[$key] = true;
                    $this->sources[$this->inFile($inside->pos, $key)] = true;
                }
            }
        }

        return isset($this->sources[$this->inFile($this->positionOf($node), $this->keys->identity($node))]);
    }

    /**
     * As in `sameClaim()`, a node with a position stands for those of its file only.
     */
    private function inFile(?Position $pos, string $key): string
    {
        return $pos === null ? $key : $key . '@' . $pos->file;
    }
}
