<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\Text;

/**
 * C2-W-146 caret escape targets in one block group.
 *
 * @internal
 */
final class CaretLines
{
    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private array $found = [];

    private bool $inCaption = false;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function collect(array $group): array
    {
        foreach ($group as $node) {
            $this->visit($node);
        }

        return array_values($this->found);
    }

    private function visit(Node $node): void
    {
        $outer = $this->inCaption;
        switch ($node->kind) {
            case NodeType::Caption:
                $this->inCaption = true;

                break;
            case NodeType::Line:
            case NodeType::Paragraph:
                $this->scan($node->children(), !$this->inCaption);

                break;
            case NodeType::Heading:
            case NodeType::DefinitionTerm:
                $this->scan($node->children(), false);

                break;
        }
        foreach ($node->slotLists() as $children) {
            foreach ($children as $child) {
                $this->visit($child);
            }
        }
        $this->inCaption = $outer;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param bool $start
     */
    private function scan(array $nodes, bool $start): void
    {
        foreach ($nodes as $at => $node) {
            if ($node->kind === NodeType::Text && ($node->value ?? '') === '') {
                continue;
            }
            if ($start && $node->kind === NodeType::Text) {
                $this->check($nodes, $at);
            }
            if ($node->hasSlot('children') && !$this->keyedLabel($node)) {
                $this->scan($node->children(), false);
            }
            $start = $node->isBreak();
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at
     */
    private function check(array $nodes, int $at): void
    {
        $node = $nodes[$at] ?? null;
        if ($node?->kind !== NodeType::Text || !str_starts_with($node->value ?? '', Atom::CARET)) {
            return;
        }
        // C2-A-161 compares adjacent text as one run. Keep the first node as the escape target.
        $value = $node->value ?? '';
        while (($next = $nodes[++$at] ?? null)?->kind === NodeType::Text) {
            $value .= $next->value;
        }
        if (
            !str_starts_with($value, '^ ')
            || Text::isBreakOnlyCaptionCaret($value, $this->inCaption, $next?->kind === NodeType::HardBreak)
        ) {
            return;
        }
        if (trim(substr($value, 2), " \t") !== '' || $this->hasContent($next)) {
            $this->found[spl_object_id($node)] = $node;
        }
    }

    private function keyedLabel(Node $node): bool
    {
        return ($node->kind === NodeType::Link || $node->kind === NodeType::Image)
            && in_array($node->field('refForm'), ['collapsed', 'shortcut'], true);
    }

    private function hasContent(?Node $next): bool
    {
        return match ($next?->kind) {
            null, NodeType::SoftBreak => false,
            NodeType::Comment => $next->field('form') !== 'line',
            default => true,
        };
    }
}
