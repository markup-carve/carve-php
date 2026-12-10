<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Tables;
use UnitEnum;

/**
 * C2-A-171 on the readonly render and export paths: a tree with no parse behind it (a host's tree) nested past the
 * block or inline depth is refused with the error `decodeTree()` and the engine path raise for it.
 *
 * @internal
 */
final class TypedDepth
{
    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! The reader's check on a tree past the depth.
     */
    public function refuse(Document $doc): void
    {
        if (TypedSources::origin($doc) !== null || !$this->exceeds($doc)) {
            return;
        }
        // The walk counts as the reader does; the reader's own check names the path of the first node past the bound.
        TreeReader::checkTreeOf(TypedTree::toInternal($doc));
    }

    /**
     * Whether every node of a host's tree can be walked in slot order (an undeclared extension slot cannot), with the
     * refusal of `refuse()` on the same walk, for a caller that walks the tree anyway.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! The reader's check on a tree past the depth.
     */
    public function walkable(Document $doc): bool
    {
        $walker = new NodeWalker($doc);
        $nodes = [$doc];
        $levels = [0, 0];
        try {
            while ($nodes !== []) {
                $node = array_pop($nodes);
                $inlines = (int)array_pop($levels);
                $blocks = (int)array_pop($levels);
                if (!$this->counted($node, $blocks, $inlines)) {
                    TreeReader::checkTreeOf(TypedTree::toInternal($doc));

                    return true;
                }
                foreach ($walker->children($node) as $child) {
                    $nodes[] = $child;
                    $levels[] = $blocks;
                    $levels[] = $inlines;
                }
            }
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Node fields whose values hold no child nodes, besides those `TreeDepth` does not walk.
     *
     * @var array<string, true>
     */
    private const UNWALKED = TreeDepth::OPAQUE_FIELDS + ['attrs' => true, 'pos' => true, 'segments' => true];

    /**
     * The depth rules of each node class seen.
     *
     * @var array<class-string, \MarkupCarve\Carve\Json\TypedDepthKind>
     */
    private array $kinds = [];

    /**
     * Whether the tree is deeper than `TreeReader::checkTree()` takes, counted as it counts. A node's child slots
     * (`NodeSlotOrder`) are searched through arrays and value objects, as `TreeDepth` searches a tree in array form.
     */
    private function exceeds(Document $doc): bool
    {
        // Parallel lists: each value, then the block and inline counts of the node that holds it.
        $values = [$doc];
        $levels = [0, 0];
        while ($values !== []) {
            $value = array_pop($values);
            $inlines = (int)array_pop($levels);
            $blocks = (int)array_pop($levels);
            if (!$value instanceof Node) {
                foreach (is_array($value) ? $value : get_object_vars($value) as $key => $field) {
                    if ((is_object($field) || is_array($field)) && !isset(self::UNWALKED[$key]) && !$field instanceof UnitEnum) {
                        $values[] = $field;
                        $levels[] = $blocks;
                        $levels[] = $inlines;
                    }
                }

                continue;
            }
            if (!$this->counted($value, $blocks, $inlines)) {
                return true;
            }
            foreach ($this->kinds[$value::class]->fields as $name) {
                $field = $value->{$name} ?? null;
                if ($field !== null && $field !== []) {
                    $values[] = $field;
                    $levels[] = $blocks;
                    $levels[] = $inlines;
                }
            }
        }

        return false;
    }

    /**
     * Moves the counts of a node's parent to those of its children; false where the node is past the depth.
     */
    private function counted(Node $node, int &$blocks, int &$inlines): bool
    {
        $kind = $this->kinds[$node::class] ??= $this->kindOf($node);
        if ($kind->inline) {
            $inlines += $kind->step;
        } else {
            $inlines = 0;
            $blocks += $kind->step;
        }
        if ($blocks > Tables::BLOCK_DEPTH || $inlines > Tables::INLINE_DEPTH) {
            return false;
        }
        if ($kind->include) {
            // C2-A-171: the children of an expanded include start again at level 0.
            $blocks = 0;
        }

        return true;
    }

    private function kindOf(Node $node): TypedDepthKind
    {
        $type = $node->type()->value;
        $fields = [];
        foreach (NodeSlotOrder::BY_KIND[$type] ?? [] as $path) {
            $fields[strstr($path, '.', true) ?: $path] = true;
        }
        $inline = isset(TreeReader::INLINE[$type]);
        $step = $inline ? (property_exists($node, 'children') ? 1 : 0) : (isset(TreeReader::CONTAINERS[$type]) ? 1 : 0);

        return new TypedDepthKind($inline, $step, $type === 'include', array_keys($fields));
    }
}
