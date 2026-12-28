<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\SourceFacts;

/**
 * C2-W-088: the texts of each leaf block, title and caption that does not read back. Each block is written and read
 * alone: beside the others, a block that splits or swallows the next one would make them look changed too.
 *
 * @internal
 */
final class FailedTexts
{
    private readonly BlankCrLines $lines;

    private readonly bool $crEnds;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\LoneBlock>
     */
    private array $blocks = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private array $texts = [];

    /**
     * @var array<string, string> The source of each block of plain words that read back, by `LoneBlock::wordsKey()`.
     */
    private array $words = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, (string|null)): (\MarkupCarve\Carve\Writer\Check\Node|null) $readAlone
     *   The parse of a block written alone, or as the source given, null where the repair budget is spent.
     * @param bool $keepsWords Whether the write depends on the block alone, so that equal plain words are compared once.
     */
    public function __construct(
        private readonly WriterState $w,
        private readonly Closure $readAlone,
        private readonly bool $keepsWords,
    ) {
        $this->lines = new BlankCrLines();
        $this->crEnds = $this->lines->written($w);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $cells Whether each table cell is read alone; its table is read whole otherwise.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null Null where the repair budget is spent.
     */
    public function of(array $group, bool $cells): ?array
    {
        $this->texts = [];
        $this->blocks = array_map(static fn (Node $node): LoneBlock => new LoneBlock($node), $group);
        while (($block = array_pop($this->blocks)) !== null) {
            $node = $block->node;
            $alone = $this->isContainer($node) || ($cells && $node->kind === NodeType::Table);
            if ($alone) {
                $this->addBlocks($block);
                if (!$this->hasOwnText($node)) {
                    continue;
                }
            }
            if (($alone && $node->kind === NodeType::Table) || ($this->isBlockParent($node) && $node->children() !== [])) {
                $node = $node->withoutBlocks();
            }
            $key = $this->keepsWords && !$node->emptied ? $block->wordsKey() : null;
            $known = $this->words[$key ?? ''] ?? null;
            $tree = $known === null ? $block->contained($node) : $node;
            $read = ($this->readAlone)($tree, $known)?->children();
            if ($read === null) {
                return null;
            }
            if ($known !== null) {
                // Read before, and charged again (C2-W-133).
                continue;
            }
            $found = $this->readLone($node, $tree, $read);
            if ($found === null || !$this->reads([$node], [$found])) {
                $this->addFailingSlots($node, $found);
            } elseif ($key !== null) {
                $this->words[$key] = implode("\n", $this->w->lines);
            }
        }

        return $this->texts;
    }

    /**
     * The texts inside the references of `$group`, by id; the next write reads them from the sidecar (C2-W-075).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, true>
     */
    public function insideReferences(array $group): array
    {
        $inside = [];
        while (($node = array_pop($group)) !== null) {
            if (($node->kind === NodeType::Link || $node->kind === NodeType::Image) && $node->field('key') !== null) {
                $inside += array_fill_keys(array_map(spl_object_id(...), $this->textsBelow([$node])), true);

                continue;
            }
            foreach ($node->slotLists() as $children) {
                array_push($group, ...$children);
            }
        }

        return $inside;
    }

    /**
     * What `$read`, the parse of `$tree`, holds for `$node` inside it, or for its first part where it splits.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param \MarkupCarve\Carve\Writer\Check\Node $tree
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read
     */
    private function readLone(Node $node, Node $tree, array $read): ?Node
    {
        $expected = [$tree];
        while (($at = array_search($node, $expected, true)) === false) {
            $outer = $expected[count($expected) - 1] ?? null;
            $held = $read[count($read) - 1] ?? null;
            if ($outer === null || $held?->type !== $outer->type || count($read) !== count($expected)) {
                return null;
            }
            $expected = $outer->children();
            $read = $held->children();
        }

        return $read[$at] ?? null;
    }

    private function isContainer(Node $node): bool
    {
        return $this->isBlockParent($node) || $node->kind === NodeType::ListNode
            || $node->kind === NodeType::DefinitionList || $node->kind === NodeType::LineBlock;
    }

    private function isBlockParent(Node $node): bool
    {
        return $node->kind === NodeType::Caption || isset(SourceFacts::BLOCK_PARENTS[$node->type]);
    }

    /**
     * Whether a container has a title or caption, which can fail beside its blocks.
     */
    private function hasOwnText(Node $node): bool
    {
        return array_diff_key($node->slotLists(), ['children' => true, 'columns' => true]) !== [];
    }

    private function addBlocks(LoneBlock $container): void
    {
        $nodes = $container->node->kind === NodeType::Table ? $this->filledCells($container->node) : $container->node->children();
        foreach ($nodes as $at => $node) {
            $this->blocks[] = new LoneBlock($node, $container, $at);
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function filledCells(Node $table): array
    {
        $cells = [];
        foreach ($table->children() as $rows) {
            foreach ($rows->children() as $row) {
                foreach ($row->children() as $cell) {
                    if ($cell->children() !== []) {
                        $cells[] = $cell;
                    }
                }
            }
        }

        return $cells;
    }

    /**
     * Adds the texts of the changed slots of a block read alone; the blocks inside it are read alone themselves.
     */
    private function addFailingSlots(Node $node, ?Node $read): void
    {
        $pending = [[$node, $read]];
        while (($pair = array_pop($pending)) !== null) {
            [$node, $parsed] = $pair;
            $slots = $parsed?->type === $node->type ? $this->slots($parsed) : [];
            foreach ($this->slots($node) as $name => $children) {
                $found = $slots[$name] ?? null;
                if ($name === 'children' && $this->isBlockParent($node)) {
                    if (!$node->emptied) {
                        $this->addBlocks(new LoneBlock($node));
                    }
                } elseif ($name === 'children' && !Compare::isInlineParent($node) && $found !== null) {
                    foreach ($children as $at => $child) {
                        $pending[] = [$child, $found[$at] ?? null];
                    }
                } elseif ($found === null || !$this->sameSlot($node, $name, $children, $found)) {
                    array_push($this->texts, ...$this->textsBelow($children));
                }
            }
        }
    }

    /**
     * @return array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function slots(Node $node): array
    {
        $slots = $node->slotLists();
        if (isset($slots['children'])) {
            // C2-W-145: with the marks of a row that a span fills.
            $slots['children'] = $node->compared();
        }

        return $slots;
    }

    /**
     * Whether the slot reads back. A lost CR belongs to a block, so inline content is compared as a paragraph.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $host
     * @param string $name
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $found
     */
    private function sameSlot(Node $host, string $name, array $children, array $found): bool
    {
        if ($this->crEnds && ($name === 'title' || ($name === 'children' && Compare::isInlineParent($host)))) {
            $children = [Node::of(NodeType::Paragraph, $children)];
            $found = [Node::of(NodeType::Paragraph, $found)];
        }

        return $this->reads($children, $found);
    }

    /**
     * Whether the nodes read back, or lose only the CRs at their line ends (C2-W-117).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read
     */
    private function reads(array $nodes, array $read): bool
    {
        return $this->w->roundState()->groupEqual($nodes, $read, false)
            || ($this->crEnds && $this->lines->losesOnlyEnds($nodes, $read));
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function textsBelow(array $nodes): array
    {
        $texts = [];
        while (($node = array_pop($nodes)) !== null) {
            if ($node->kind === NodeType::Text) {
                $texts[] = $node;
            }
            foreach ($node->slotLists() as $children) {
                array_push($nodes, ...$children);
            }
        }

        return $texts;
    }
}
