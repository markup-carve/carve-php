<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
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

    public function __construct(private readonly Node $doc)
    {
    }

    public function apply(RenderLog $log): void
    {
        $out = [];
        foreach ($log->entries as $entry) {
            $node = $entry['node'];
            $content = [];
            if ($node !== null && $this->ofAttributes($entry['code'])) {
                while ($out !== [] && $this->holds($node, $out[array_key_last($out)]['node'])) {
                    $content[] = array_pop($out);
                }
            }
            $out[] = $entry;
            while ($content !== []) {
                $out[] = array_pop($content);
            }
        }
        $log->entries = $out;
    }

    private function ofAttributes(string $code): bool
    {
        return $code === DiagnosticCode::CarrierAttributeDropped->value || $code === DiagnosticCode::DestinationDenied->value;
    }

    private function holds(Node $node, ?Node $other): bool
    {
        if ($other === null || $other === $node) {
            return false;
        }
        // Most losses in a row are of siblings, whose places tell them apart without a walk.
        if ($other->file === $node->file && $other->start >= 0 && $other->end <= $node->start) {
            return false;
        }
        $spans = $this->spans ??= $this->spans();
        if (!isset($spans[$node], $spans[$other])) {
            return false;
        }

        return $spans[$other][0] > $spans[$node][0] && $spans[$other][1] <= $spans[$node][1];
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
