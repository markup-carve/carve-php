<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use WeakMap;
use function count;
use function is_array;

/**
 * The source-layout facts a typed parse records as it closes nodes. A fact is keyed by the node's kind and byte range:
 * resolution replaces readonly nodes with copies that keep both. A node without a position (a joined table row or cell,
 * C2-A-158) is keyed by itself; tables close after resolution, so those nodes are final.
 *
 * @phpstan-type Fact bool|int|string|array<array-key, int|string|array<array-key, int|string>>
 *
 * @internal
 */
final class LayoutFacts
{
    /**
     * @var array<string, array<string, Fact>>
     */
    private array $facts = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, array<string, Fact>>
     */
    private WeakMap $unplaced;

    public function __construct()
    {
        $this->unplaced = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, Fact> $facts
     */
    public function addUnplaced(Node $node, array $facts): void
    {
        $this->unplaced[$node] = $facts;
    }

    /**
     * Whether a node without a position has facts.
     */
    public function hasUnplaced(): bool
    {
        return count($this->unplaced) > 0;
    }

    public function isUnplaced(Node $node): bool
    {
        return isset($this->unplaced[$node]);
    }

    /**
     * A copy of a node without a position keeps its facts.
     */
    public function replaced(Node $before, Node $after): void
    {
        if (isset($this->unplaced[$before])) {
            $this->unplaced[$after] = $this->unplaced[$before];
        }
    }

    /**
     * Drops the wraps of a joined cell paragraph that name none of these children.
     *
     * @param \MarkupCarve\Carve\Ast\Node $paragraph
     * @param array<int, true> $children By their place in the paragraph.
     */
    public function keepWraps(Node $paragraph, array $children): void
    {
        $facts = $this->unplaced[$paragraph] ?? [];
        if (is_array($facts['cellWraps'] ?? null)) {
            $kept = [];
            foreach ($facts['cellWraps'] as $wrap) {
                if (is_array($wrap) && isset($children[$wrap['child'] ?? -1])) {
                    $kept[] = $wrap;
                }
            }
            $facts['cellWraps'] = $kept;
            $this->unplaced[$paragraph] = $facts;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param int $start
     * @param int $end
     * @param array<string, Fact> $facts
     */
    public function add(NodeType $kind, int $start, int $end, array $facts): void
    {
        $key = $kind->value . ':' . $start . ':' . $end;
        $this->facts[$key] = $facts + ($this->facts[$key] ?? []);
    }

    /**
     * A node whose range grows, as a caption attaches to it, keeps its facts.
     */
    public function extend(NodeType $kind, int $start, int $end, int $newEnd): void
    {
        $key = $kind->value . ':' . $start . ':' . $end;
        if (isset($this->facts[$key])) {
            $this->facts[$kind->value . ':' . $start . ':' . $newEnd] = $this->facts[$key];
        }
    }

    /**
     * @return array<string, Fact>
     */
    public function of(Node $node, NodeType $kind, ?Position $pos): array
    {
        if ($pos === null) {
            return $this->unplaced[$node] ?? [];
        }

        return $this->facts[$kind->value . ':' . $pos->startOffset . ':' . $pos->endOffset] ?? [];
    }
}
