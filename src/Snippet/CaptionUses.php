<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\ClaimedFence;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;

/**
 * C2-N-073 and C2-N-074. Expand the child once. A transform may later expose the directive's fallback.
 *
 * @internal
 */
final class CaptionUses
{
    /**
     * @var array<int, array<\MarkupCarve\Carve\Node>>
     */
    private array $fallbacks = [];

    public function pair(Node $include): void
    {
        $source = $include->caption();
        $copy = isset($include->children[0]) ? ClaimedFence::caption($include->children[0]) : null;
        if ($source !== null && $copy !== null) {
            $this->matchUses($source, $copy);
        }
    }

    private function matchUses(Node $source, Node $copy): void
    {
        if ($source->kind !== $copy->kind) {
            return;
        }
        if ($copy->kind === NodeType::SnippetUse && $source->f['name'] === $copy->f['name']) {
            $copy->layout['snippetAuthoredUse'] = $source;
            $copy->layout['captionUses'] = $this;

            return;
        }
        $originals = $this->nodes($source);
        foreach ($this->nodes($copy) as $i => $child) {
            if (isset($originals[$i])) {
                $this->matchUses($originals[$i], $child);
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function nodes(Node $parent): array
    {
        $children = [];
        Expander::eachList($parent, function (array $nodes) use (&$children): void {
            array_push($children, ...$nodes);
        });

        return $children;
    }

    /**
     * @param \MarkupCarve\Carve\Node $use
     * @param array<\MarkupCarve\Carve\Node> $placed
     */
    public function remember(Node $use, array $placed): void
    {
        $original = $use->layout['snippetAuthoredUse'];
        if (!$original instanceof Node) {
            return;
        }
        $fallback = [];
        foreach ($placed as $node) {
            $copy = Extensions::copy($node);
            if (($copy->layout[Placement::STANDS_FOR] ?? null) === $original && $copy->kind === NodeType::Text) {
                $copy->start = $original->start;
                $copy->end = $original->end;
            }
            $copy->layout[Placement::REPLACES] = $original;
            $fallback[] = $copy;
        }
        $this->fallbacks[spl_object_id($original)] = $fallback;
    }

    public function mirror(?Node $source): void
    {
        if ($source === null || $this->fallbacks === []) {
            return;
        }
        Expander::eachList($source, function (array &$nodes): void {
            $out = [];
            foreach ($nodes as $node) {
                $placed = $this->fallbacks[spl_object_id($node)] ?? null;
                if ($placed !== null) {
                    array_push($out, ...$placed);
                } else {
                    $this->mirror($node);
                    $out[] = $node;
                }
            }
            $nodes = $out;
        });
    }
}
