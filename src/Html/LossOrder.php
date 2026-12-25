<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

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
     * Sorts the losses of `$node` and its content at the end of `$log`: those of a copy authored in front of the node
     * and of an extension node itself, those of its attributes, the others.
     */
    private function attributesFirst(RenderLog $log, Node $node): void
    {
        $from = count($log->entries);
        $before = [];
        $own = [];
        $others = [];
        while ($from > 0 && $this->holds($node, $log->entries[$from - 1]['node'])) {
            $entry = $log->entries[--$from];
            if ($entry['node'] === $node && $this->ofAttributes($entry['code'])) {
                $own[] = $entry;
            } elseif ($entry['node'] === $node && RenderLog::ofExtension($entry['code'])) {
                $before[] = $entry;
            } elseif ($entry['node'] !== null && $this->authoredBefore($entry['node'], $node)) {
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
        while ($stack !== []) {
            [$node, $first] = array_pop($stack);
            if ($first !== null) {
                $spans[$node] = [$first, $at];

                continue;
            }
            $stack[] = [$node, ++$at];
            foreach (Walk::allKids($node) as $child) {
                $stack[] = [$child, null];
            }
        }

        return $spans;
    }
}
