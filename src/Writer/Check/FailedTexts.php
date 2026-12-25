<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: the texts of each leaf block, title and caption that a written group does not read back.
 *
 * @internal
 */
final class FailedTexts
{
    private readonly BlankCrLines $lines;

    private readonly bool $crEnds;

    public function __construct(private readonly WriterState $w)
    {
        $this->lines = new BlankCrLines();
        $this->crEnds = $this->lines->written($w);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read The blocks the written group reads as.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function of(array $group, array $read): array
    {
        $texts = [];
        $pending = $this->pairs($group, $read);
        while (($pair = array_pop($pending)) !== null) {
            [$node, $parsed] = $pair;
            $slots = $parsed?->type === $node->type ? $this->slots($parsed) : [];
            foreach ($this->slots($node) as $name => $children) {
                $found = $slots[$name] ?? null;
                if ($name === 'children' && !Compare::isInlineParent($node)) {
                    // Paired by place: matching equal blocks in order would lose a repeated one.
                    array_push($pending, ...$this->pairs($children, $found ?? []));
                } elseif ($found === null || !$this->sameSlot($node, $name, $children, $found)) {
                    array_push($texts, ...$this->textsBelow($children));
                }
            }
        }

        return $texts;
    }

    /**
     * Those of `$texts` that stand inside a link or image of `$group` with a reference form.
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
            if ($node->field('refForm') !== null) {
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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node|null}>
     */
    private function pairs(array $nodes, array $read): array
    {
        $pairs = [];
        foreach ($nodes as $at => $node) {
            $pairs[] = [$node, $read[$at] ?? null];
        }

        return $pairs;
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
     * Whether the slot reads back, or loses only the CRs at its line ends (C2-W-117). Such a CR belongs to a block, so
     * inline content is compared as a paragraph.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $host
     * @param string $name
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $found
     */
    private function sameSlot(Node $host, string $name, array $children, array $found): bool
    {
        if ($this->w->roundState()->groupEqual($children, $found, false)) {
            return true;
        }
        if (!$this->crEnds) {
            return false;
        }
        if ($name === 'title' || ($name === 'children' && Compare::isInlineParent($host))) {
            $children = [Node::of(NodeType::Paragraph, $children)];
            $found = [Node::of(NodeType::Paragraph, $found)];
        }

        return $this->lines->losesOnlyEnds($children, $found);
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
