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
     * The blocks to read, and the container of each.
     *
     * @var list<array{\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node|null}>
     */
    private array $blocks = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private array $texts = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node): (\MarkupCarve\Carve\Writer\Check\Node|null) $readAlone The
     *   parse of a block written alone, null where the repair budget is spent.
     */
    public function __construct(private readonly WriterState $w, private readonly Closure $readAlone)
    {
        $this->lines = new BlankCrLines();
        $this->crEnds = $this->lines->written($w);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null Null where the repair budget is spent.
     */
    public function of(array $group): ?array
    {
        $this->texts = [];
        $this->blocks = [];
        foreach ($group as $node) {
            $this->blocks[] = [$node, null];
        }
        while (($block = array_pop($this->blocks)) !== null) {
            [$node, $container] = $block;
            if ($this->isPlainContainer($node)) {
                $this->addBlocks($node);

                continue;
            }
            $alone = $container === null ? $node : $this->inContainer($node, $container);
            $read = ($this->readAlone)($alone)?->children();
            if ($read === null) {
                return null;
            }
            if (!$this->reads([$alone], $read)) {
                $this->addFailingSlots($alone, $read[0] ?? null);
            }
        }

        return $this->texts;
    }

    /**
     * Those of `$texts` that stand inside a reference link or image of `$group`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function insideReferences(array $group, array $texts): array
    {
        $inside = [];
        while (($node = array_pop($group)) !== null) {
            if (($node->kind === NodeType::Link || $node->kind === NodeType::Image) && $node->field('key') !== null) {
                $below = $this->textsBelow([$node]);
                $inside += array_fill_keys(array_map(spl_object_id(...), $below), true);

                continue;
            }
            foreach ($node->slotLists() as $children) {
                array_push($group, ...$children);
            }
        }

        return array_values(array_filter($texts, static fn (Node $text): bool => isset($inside[spl_object_id($text)])));
    }

    /**
     * The container in which a block of a container is read alone: a definition is one only outside (C2-B-081), and a line can
     * start a list only in an item.
     */
    private function inContainer(Node $block, Node $container): Node
    {
        return $container->kind === NodeType::ListItem ? $block->listed() : $block->quoted();
    }

    /**
     * A container without a title or caption: only its blocks can fail.
     */
    private function isPlainContainer(Node $node): bool
    {
        return array_diff_key($node->slotLists(), ['children' => true]) === []
            && ($node->kind === NodeType::ListNode || $this->isBlockParent($node));
    }

    private function isBlockParent(Node $node): bool
    {
        return $node->kind === NodeType::Caption || isset(SourceFacts::BLOCK_PARENTS[$node->type]);
    }

    private function addBlocks(Node $container): void
    {
        foreach ($container->children() as $child) {
            $this->blocks[] = [$child, $container];
        }
    }

    /**
     * Adds the texts of the changed slots of a block read alone; the blocks inside it are read alone themselves.
     */
    private function addFailingSlots(Node $alone, ?Node $read): void
    {
        $pending = [[$alone, $read]];
        while (($pair = array_pop($pending)) !== null) {
            [$node, $parsed] = $pair;
            $slots = $parsed?->type === $node->type ? $this->slots($parsed) : [];
            foreach ($this->slots($node) as $name => $children) {
                $found = $slots[$name] ?? null;
                // The container made around the block has no path.
                if ($name === 'children' && $this->isBlockParent($node) && $node->path !== '') {
                    $this->addBlocks($node);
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
    private function textsBelow(array $nodes): array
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
