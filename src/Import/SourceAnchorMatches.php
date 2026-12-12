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
     * @var list<array{tag: string, attrs: array<string, string>, start: int, end: int}>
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

    /**
     * @var array<int, array{node: \MarkupCarve\Carve\Import\HtmlNode, start: int, end: int}>
     */
    private array $originalAnchors = [];

    /**
     * Start and close of the original behind a clone, where known.
     *
     * @var array<int, array{start: int, close: int}>
     */
    private array $origins = [];

    /**
     * @var array<string, list<array{start: int, end: int}>>
     */
    private array $detachedCloses = [];

    /**
     * @param array<string, list<array{start: int, end: int}>> $closes
     */
    public function setDetachedCloses(array $closes): void
    {
        $this->detachedCloses = $closes;
    }

    public function noteOrigin(HtmlNode $node, int $start, int $close): void
    {
        $this->origins[spl_object_id($node)] = ['start' => $start, 'close' => $close];
    }

    /**
     * A clone that reopens its closed original starts at the original's tag. One that the closer itself made, around
     * content from before that closer, starts with its content.
     */
    public function cloneStart(HtmlNode $node, int $contentStart): int
    {
        $origin = $this->origins[spl_object_id($node)] ?? null;

        return $origin !== null && $contentStart >= $origin['close'] ? $origin['start'] : $contentStart;
    }

    public function remember(HtmlNode $node): void
    {
        $this->anchors[] = [
            'tag' => $node->tag(),
            'attrs' => $node->attrs,
            'start' => $node->sourceStart,
            'end' => $node->sourceEnd,
        ];
        $this->originalAnchors[spl_object_id($node)] = [
            'node' => $node,
            'start' => $node->sourceStart,
            'end' => $node->sourceEnd,
        ];
    }

    public function finalizeOriginals(string $html): void
    {
        foreach ($this->originalAnchors as $id => $original) {
            $at = $original['node']->sourceEnd;
            if (
                $at >= 0 && $at < $original['end'] && substr($html, $at, 2) !== '</'
                && $original['node']->parent?->tag() !== 'p'
            ) {
                $this->reports[$id] = ['start' => $original['start'], 'end' => $original['end']];
            }
        }
        $this->originalAnchors = [];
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
                $queries[$clone->tag() . serialize($clone->attrs)][] = ['node' => $clone, 'position' => $position];
            }
        }
        $groups = [];
        foreach ($this->anchors as $anchor) {
            $key = $anchor['tag'] . serialize($anchor['attrs']);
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
            $parent = $clone['node']->parent;
            $end = $origin['end'];
            $close = $this->firstDetachedClose($clone['node']->tag(), $position);
            if ($close !== null) {
                $end = $close['end'];
            } elseif ($position >= $origin['end']) {
                $end = max($end, $this->lastSourcePosition($clone['node']));
            }
            $this->reports[spl_object_id($clone['node'])] = $parent !== null
                && $parent->sourceStart > $origin['start'] && $parent->sourceEnd >= $position
                ? ['start' => $parent->sourceStart, 'end' => $parent->sourceEnd]
                : ['start' => $origin['start'], 'end' => $end];
        }
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function firstDetachedClose(string $tag, int $position): ?array
    {
        $closes = $this->detachedCloses[$tag] ?? [];
        $left = 0;
        $right = count($closes);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($closes[$middle]['start'] < $position) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }

        return $closes[$left] ?? null;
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

    private function lastSourcePosition(HtmlNode $node): int
    {
        $end = $node->sourceEnd;
        foreach ($node->children as $child) {
            $end = max($end, $this->lastSourcePosition($child));
        }

        return $end;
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
