<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Placement;
use SplObjectStorage;
use function is_array;

/**
 * The include sites of the engine nodes, as {@see IncludeChains} gives them for readonly nodes.
 *
 * @internal
 */
final class NodeIncludeChains
{
    /**
     * @var string
     */
    private const CHAIN = 'includeChain';

    /**
     * @var string
     */
    private const PLACES = 'includePlaces';

    /**
     * The sites of the first reach of each place and each file, before the transforms.
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\KeptIncludeSites>
     */
    private array $places = [];

    /**
     * C2-T-020: the include sites from the top-level document inward of every node inside an expanded include.
     *
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return \SplObjectStorage<\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Diagnostics\IncludeSite>>
     */
    public function of(Node $doc): SplObjectStorage
    {
        /** @var \SplObjectStorage<\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Diagnostics\IncludeSite>> $chains */
        $chains = new SplObjectStorage();
        $stack = [[$doc, []]];
        while ($stack !== []) {
            [$node, $chain] = array_pop($stack);
            $own = $node->layout[self::CHAIN] ?? null;
            $chain = $own instanceof KeptIncludeSites ? $own->sites : $chain;
            if ($chain !== []) {
                $chains[$node] = $chain;
                // C2-N-093: a finding on a use names the use, which the copy in its place replaced.
                $use = (new Placement())->useOf($node);
                if ($use !== null) {
                    $chains[$use] = $chain;
                }
            }
            $inner = $chain;
            if ($node->kind === NodeType::IncludeNode) {
                $inner[] = Findings::site($node->file, $node->start, $node->end);
            }
            foreach ($node->children ?? [] as $child) {
                $stack[] = [$child, $inner];
            }
            foreach ($this->fieldNodes($node) as $child) {
                $stack[] = [$child, $chain];
            }
        }

        return $chains;
    }

    /**
     * A document transform may move a node out of its include, so each node keeps the include sites it had before.
     *
     * @param \MarkupCarve\Carve\Node $doc
     */
    public function keep(Node $doc): void
    {
        $chains = $this->of($doc);
        // The walk runs from the end of the document, so the first reach of a place is written last.
        foreach ($chains as $node) {
            $kept = new KeptIncludeSites($chains[$node]);
            $node->layout[self::CHAIN] = $kept;
            $this->places[$this->place($node)] = $kept;
            $this->places['file:' . $node->file] = $kept;
        }
        $doc->layout[self::PLACES] = $this;
    }

    /**
     * The include sites `$node` had before the transforms, or else those of the first reach of its place or file.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null
     */
    public function kept(Node $doc, Node $node): ?array
    {
        $own = $node->layout[self::CHAIN] ?? null;
        if ($own instanceof KeptIncludeSites) {
            return $own->sites;
        }
        $before = $doc->layout[self::PLACES] ?? null;
        if (!$before instanceof self) {
            return null;
        }

        return ($before->places[$this->place($node)] ?? $before->places['file:' . $node->file] ?? null)?->sites;
    }

    private function place(Node $node): string
    {
        return $node->start . ':' . $node->end . ':' . $node->file;
    }

    /**
     * The nodes of the fields of a node in order, those in an extension's named slots included.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function fieldNodes(Node $node): array
    {
        $nodes = [];
        $pending = [$node->f];
        while ($pending !== []) {
            $value = array_pop($pending);
            if ($value instanceof Node) {
                $nodes[] = $value;
            } elseif (is_array($value)) {
                array_push($pending, ...array_reverse(array_values($value)));
            }
        }

        return $nodes;
    }
}
