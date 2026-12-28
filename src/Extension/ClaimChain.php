<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;

/**
 * The claims around the node a claim pass reads. A transform may keep the node it was given, which is not claimed again,
 * and a claim whose result is claimed again without end fails.
 *
 * @internal
 */
final class ClaimChain
{
    private ?ClaimLink $current = null;

    /**
     * The claims in the outermost one that failed, by extension and body: their copies have the same result.
     *
     * @var array<string, array<string, list<\MarkupCarve\Carve\Extension\ClaimLink>>>
     */
    private array $failed = [];

    private readonly ResultNesting $nesting;

    private readonly DiffNodeKeys $keys;

    public function __construct()
    {
        $this->nesting = new ResultNesting();
        $this->keys = new DiffNodeKeys(joinsTexts: true);
    }

    /**
     * Whether the pass reads the result of a claim.
     */
    public function inside(): bool
    {
        return $this->current !== null;
    }

    public function repeats(Claim $claim): bool
    {
        return $this->current !== null && $this->current->repeats($claim);
    }

    /**
     * Whether the claim is known to fail. Never outside the result of a claim.
     */
    public function failed(string $extension, Claim $claim): bool
    {
        foreach ($this->failed[$extension][$claim->source->body] ?? [] as $link) {
            if ($link->sameClaim($claim)) {
                $this->current?->refuseBuilt($claim);

                return true;
            }
        }

        return false;
    }

    /**
     * The levels of the results up to the one of a claim, or null where it nests too deep.
     *
     * @param \MarkupCarve\Carve\Ast\Node $result
     * @param \MarkupCarve\Carve\Extension\GivenNodes $given Holds
     *   the nodes the transform was given.
     */
    public function nesting(Node $result, GivenNodes $given): ?int
    {
        if (
            ($result instanceof BlockExtension || $result instanceof InlineExtension)
            && $result->children === [] && ($result->fallback ?? []) === [] && $result->slots === null
        ) {
            return $this->current === null ? 0 : $this->current->nesting;
        }

        return $this->nesting->of($result, $this->current, $given);
    }

    public function link(Claim $claim, int $nesting): ClaimLink
    {
        return new ClaimLink($claim, $this->current, $nesting, $this->keys);
    }

    /**
     * What `$read` gives for the result of a claim, or null if its nodes are claimed without end.
     *
     * @template T of object
     *
     * @param \MarkupCarve\Carve\Extension\ClaimLink $link
     * @param string $extension
     * @param \Closure(): T $read
     *
     * @return T|null
     */
    public function read(ClaimLink $link, string $extension, Closure $read): ?object
    {
        $outer = $this->current;
        $this->current = $link;
        try {
            return $read();
        } catch (EndlessClaim $endless) {
            if ($endless->link !== $link) {
                throw $endless;
            }
            $this->failed[$extension][$link->body()][] = $link;

            return null;
        } finally {
            $this->current = $outer;
            if ($outer === null) {
                $this->failed = [];
            }
        }
    }
}
