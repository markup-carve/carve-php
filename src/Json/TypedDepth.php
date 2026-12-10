<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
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
     * The depth rules of each node class seen.
     *
     * @var array<class-string, \MarkupCarve\Carve\Json\TypedDepthKind>
     */
    private array $kinds = [];

    /**
     * The declared slots of each extension name of the document walked.
     *
     * @var array<string, array<string>>
     */
    private array $declaredSlots = [];

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! The reader's check on a tree past the depth.
     */
    public function refuse(Document $doc): void
    {
        if (TypedSources::origin($doc) === null) {
            $this->walk($doc, false);
        }
    }

    /**
     * Whether the tree holds no extension slot its document leaves undeclared (`NodeWalker` cannot walk one), with the
     * refusal of `refuse()` on the same walk, for a caller that needs both.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! The reader's check on a tree past the depth.
     */
    public function walkable(Document $doc): bool
    {
        return $this->walk($doc, true);
    }

    /**
     * Walks the child slots of every node (`NodeSlotOrder`), through arrays and value objects, counting levels as
     * `TreeReader::checkTree()` counts them. Past the depth the reader's own check runs on the engine form, which names
     * the path of the first node past the bound.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param bool $slots Stop at an undeclared extension slot.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return bool False at an undeclared extension slot.
     */
    private function walk(Document $doc, bool $slots): bool
    {
        $this->declaredSlots = [];
        foreach ($doc->extensions ?? [] as $extension) {
            $this->declaredSlots[$extension->name] = $extension->slots;
        }
        // Parallel lists: each value, then the block and inline counts of the node that holds it.
        $values = [$doc];
        $levels = [0, 0];
        while ($values !== []) {
            $value = array_pop($values);
            $inlines = (int)array_pop($levels);
            $blocks = (int)array_pop($levels);
            if (!$value instanceof Node) {
                $this->push(is_array($value) ? $value : get_object_vars($value), $blocks, $inlines, $values, $levels);

                continue;
            }
            if (!$this->counted($value, $blocks, $inlines)) {
                TreeReader::checkTreeOf(TypedTree::toInternal($doc));

                return true;
            }
            if ($slots && !$this->declared($value)) {
                return false;
            }
            $fields = [];
            foreach ($this->kinds[$value::class]->fields as $name) {
                $fields[] = $value->{$name} ?? null;
            }
            $this->push($fields, $blocks, $inlines, $values, $levels);
        }

        return true;
    }

    /**
     * Pushes the values that can hold nodes, with the counts of the node that holds them.
     *
     * @param array<mixed> $fields
     * @param int $blocks
     * @param int $inlines
     * @param array<mixed> $values
     * @param array<int> $levels
     */
    private function push(array $fields, int $blocks, int $inlines, array &$values, array &$levels): void
    {
        foreach ($fields as $field) {
            if ((is_object($field) && !$field instanceof UnitEnum) || (is_array($field) && $field !== [])) {
                $values[] = $field;
                $levels[] = $blocks;
                $levels[] = $inlines;
            }
        }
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

    /**
     * Whether an extension's slots are among those its document declares for its name, as `NodeWalker` requires.
     */
    private function declared(Node $node): bool
    {
        if (!$node instanceof BlockExtension && !$node instanceof InlineExtension) {
            return true;
        }
        $declared = $this->declaredSlots[$node->name] ?? null;

        return $declared === null || $node->slots === null || array_diff(array_keys($node->slots->items), $declared) === [];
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
