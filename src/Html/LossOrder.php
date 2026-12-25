<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;
use WeakMap;

/**
 * C2-H-205: the losses of the attributes of a node stand in front of those of its content, which the renderer writes first.
 *
 * @internal
 */
final class LossOrder
{
    /**
     * The first and the last number in a walk of the tree of every node under a node; null until a loss needs it.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Node, array{int, int}>|null
     */
    private ?WeakMap $spans = null;

    private readonly Placement $placement;

    public function __construct(private readonly Node $doc)
    {
        $this->placement = new Placement();
    }

    public function apply(RenderLog $log): void
    {
        $entries = $log->entries;
        $log->entries = [];
        foreach ($entries as $entry) {
            $log->entries[] = $entry;
            if ($entry['node'] !== null && $this->ofAttributes($entry['code'])) {
                $this->attributesFirst($log, $entry['node']);
            }
        }
    }

    /**
     * Sorts the losses of `$node` and its content at the end of `$log`: those of earlier siblings it
     * released and of an extension node itself, those of its attributes, the others. Only a paragraph without a
     * caption keeps the losses of a copy authored before it in front.
     */
    private function attributesFirst(RenderLog $log, Node $node): void
    {
        $from = count($log->entries);
        $paragraph = $node->kind === NodeType::Paragraph && !isset($node->f['caption']);
        $before = [];
        $own = [];
        $others = [];
        while ($from > 0) {
            $entry = $log->entries[$from - 1];
            $sibling = $entry['released'] && $entry['node'] !== null && $this->authoredBefore($entry['node'], $node);
            if (!$sibling && !$this->holds($node, $entry['node'])) {
                break;
            }
            $from--;
            if ($entry['node'] === $node && $this->ofAttributes($entry['code'])) {
                $own[] = $entry;
            } elseif ($entry['node'] === $node && $log->ofExtension($entry['code'])) {
                $before[] = $entry;
            } elseif ($sibling || $paragraph && $entry['node'] !== null && $this->authoredBefore($entry['node'], $node)) {
                $before[] = $entry;
            } else {
                $others[] = $entry;
            }
        }
        if ($others === []) {
            return;
        }
        foreach ([$before, $own, $others] as $group) {
            foreach (array_reverse($group) as $entry) {
                $log->entries[$from++] = $entry;
            }
        }
    }

    private function ofAttributes(string $code): bool
    {
        return $code === DiagnosticCode::CarrierAttributeDropped->value || $code === DiagnosticCode::DestinationDenied->value;
    }

    private function authoredBefore(Node $other, Node $node): bool
    {
        $place = $this->placement->standIn($other);
        $own = $this->placement->standIn($node);

        return $place->file === $own->file && $place->start >= 0 && $place->start < $own->start;
    }

    private function holds(Node $node, ?Node $other): bool
    {
        if ($other === null || $other === $node) {
            return $other !== null;
        }
        // Most losses in a row are of siblings, whose places tell them apart without a walk.
        if ($other->file === $node->file && $other->start >= 0 && $other->end <= $node->start) {
            return false;
        }
        $spans = $this->spans ??= $this->spans();
        $outer = $spans[$node] ?? $spans[$this->placement->standIn($node)] ?? null;
        $inner = $spans[$other] ?? $spans[$this->placement->standIn($other)] ?? null;

        return $outer !== null && $inner !== null && $inner[0] > $outer[0] && $inner[1] <= $outer[1];
    }

    /**
     * @return \WeakMap<\MarkupCarve\Carve\Node, array{int, int}>
     */
    private function spans(): WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Node, array{int, int}> $spans */
        $spans = new WeakMap();
        $at = 0;
        $stack = [[$this->doc, null]];
        $notes = [];
        while ($stack !== [] || $notes !== []) {
            // C2-H-205: the losses of a note stand where the notes are written, so no node around its reference holds them.
            [$node, $first] = $stack === [] ? [array_pop($notes), null] : array_pop($stack);
            if ($first !== null) {
                $spans[$node] = [$first, $at];

                continue;
            }
            $stack[] = [$node, ++$at];
            foreach (Walk::allKids($node) as $child) {
                if ($node->kind === NodeType::InlineFootnote) {
                    $notes[] = $child;
                } else {
                    $stack[] = [$child, null];
                }
            }
        }

        return $spans;
    }
}
