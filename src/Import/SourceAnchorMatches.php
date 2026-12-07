<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use SplPriorityQueue;

/**
 * Explicit source anchors available to parser-created anchor clones.
 *
 * @internal
 */
final class SourceAnchorMatches
{
    /**
     * Original source anchors.
     *
     * @var list<array{attrs: array<string, string>, start: int, end: int}>
     */
    private array $anchors = [];

    /**
     * Cloned anchors awaiting source positions.
     *
     * @var list<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private array $clones = [];

    /**
     * @var array<int, array{start: int, end: int}>
     */
    private array $reports = [];

    public function remember(HtmlNode $node): void
    {
        $this->anchors[] = [
            'attrs' => $node->attrs,
            'start' => $node->sourceStart,
            'end' => $node->sourceEnd,
        ];
    }

    public function noteClone(HtmlNode $node): void
    {
        $this->clones[] = $node;
    }

    public function matchClones(): void
    {
        if ($this->clones === []) {
            return;
        }
        $queries = [];
        foreach ($this->clones as $clone) {
            $position = $this->firstSourcePosition($clone);
            if ($position !== null) {
                $queries[serialize($clone->attrs)][] = ['node' => $clone, 'position' => $position];
            }
        }
        $groups = [];
        foreach ($this->anchors as $anchor) {
            $key = serialize($anchor['attrs']);
            if (isset($queries[$key])) {
                $groups[$key][] = ['start' => $anchor['start'], 'end' => $anchor['end']];
            }
        }
        foreach ($queries as $key => $clones) {
            if (isset($groups[$key])) {
                $this->matchGroup($groups[$key], $clones);
            }
        }
    }

    /**
     * @param list<array{start: int, end: int}> $anchors
     * @param list<array{node: \MarkupCarve\Carve\Import\HtmlNode, position: int}> $clones
     */
    private function matchGroup(array $anchors, array $clones): void
    {
        usort($anchors, $this->byStart(...));
        usort($clones, $this->byPosition(...));
        $active = new SplPriorityQueue();
        $active->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $next = 0;
        $count = count($anchors);
        foreach ($clones as $clone) {
            $position = $clone['position'];
            while ($next < $count && $anchors[$next]['start'] <= $position) {
                $active->insert($anchors[$next], $anchors[$next]['start']);
                $next++;
            }
            while (!$active->isEmpty()) {
                /** @var array{start: int, end: int} $top */
                $top = $active->top();
                if ($top['end'] >= $position) {
                    break;
                }
                $active->extract();
            }
            if ($active->isEmpty()) {
                continue;
            }
            /** @var array{start: int, end: int} $origin */
            $origin = $active->top();
            $this->reports[spl_object_id($clone['node'])] = $origin;
        }
    }

    /**
     * @param array{start: int, end: int} $a
     * @param array{start: int, end: int} $b
     */
    private function byStart(array $a, array $b): int
    {
        return $a['start'] <=> $b['start'];
    }

    /**
     * @param array{node: \MarkupCarve\Carve\Import\HtmlNode, position: int} $a
     * @param array{node: \MarkupCarve\Carve\Import\HtmlNode, position: int} $b
     */
    private function byPosition(array $a, array $b): int
    {
        return $a['position'] <=> $b['position'];
    }

    private function firstSourcePosition(HtmlNode $node): ?int
    {
        if ($node->sourceStart >= 0) {
            return $node->sourceStart;
        }
        foreach ($node->children as $child) {
            $position = $this->firstSourcePosition($child);
            if ($position !== null) {
                return $position;
            }
        }

        return null;
    }

    public function clearAnchors(): void
    {
        $this->anchors = [];
        $this->clones = [];
    }

    /**
     * @return array{start: int, end: int}|null
     */
    public function reportRange(HtmlNode $node): ?array
    {
        return $this->reports[spl_object_id($node)] ?? null;
    }
}
