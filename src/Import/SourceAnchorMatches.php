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
     * @var list<array{tag: string, attrs: array<string, string>, start: int, end: int, fromParagraph: bool}>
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
            'fromParagraph' => $node->parent?->isElement('p') ?? false,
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

    public function matchClones(string $html): void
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
        $tagStarts = [];
        foreach ($this->anchors as $anchor) {
            $tagStarts[$anchor['tag']][] = $anchor['start'];
            $key = $anchor['tag'] . serialize($anchor['attrs']);
            if (isset($queries[$key])) {
                $groups[$key][] = ['start' => $anchor['start'], 'end' => $anchor['end'], 'fromParagraph' => $anchor['fromParagraph']];
            }
        }
        foreach ($tagStarts as &$starts) {
            sort($starts, SORT_NUMERIC);
        }
        unset($starts);
        foreach ($queries as $key => $clones) {
            if (isset($groups[$key])) {
                $this->matchGroup($groups[$key], $clones, $tagStarts[$clones[0]['node']->tag()] ?? [], $html);
            }
        }
    }

    /**
     * @param list<array{start: int, end: int, fromParagraph: bool}> $anchors
     * @param list<array{node: \MarkupCarve\Carve\Import\HtmlNode, position: int}> $clones
     * @param list<int> $tagStarts
     * @param string $html
     */
    private function matchGroup(array $anchors, array $clones, array $tagStarts, string $html): void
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
            $nextOriginal = $this->nextOriginalStart($tagStarts, $position);
            $tableLimit = $this->tableBoundary($html, $origin['start'], $position);
            $limit = $tableLimit ?? $nextOriginal ?? strlen($html);
            $close = $this->firstDetachedClose($clone['node']->tag(), $position);
            if ($origin['fromParagraph']) {
                $sourceClose = $this->firstSourceClose($html, $clone['node']->tag(), $position);
                if ($sourceClose !== null && ($close === null || $sourceClose['start'] < $close['start'])) {
                    $close = $sourceClose;
                }
            }
            if ($tableLimit !== null && ($close === null || $close['start'] >= $limit)) {
                $close = $this->firstSourceClose($html, $clone['node']->tag(), $position);
            }
            if ($close !== null && $close['start'] < $limit) {
                $end = $close['end'];
            } elseif ($position >= $origin['end']) {
                $textEnd = SourceLocations::fosteredTextEnd(
                    $html,
                    $clone['node']->plain(),
                    $origin['end'],
                    $limit,
                );
                $end = max($end, $textEnd ?? $end, min($this->lastElementEnd($clone['node']), $limit));
            }
            $this->reports[spl_object_id($clone['node'])] = $parent !== null
                && !$origin['fromParagraph'] && $parent->sourceStart > $origin['start'] && $parent->sourceEnd >= $position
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
     * @param list<int> $starts
     * @param int $position
     */
    private function nextOriginalStart(array $starts, int $position): ?int
    {
        $left = 0;
        $right = count($starts);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($starts[$middle] <= $position) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }

        return $starts[$left] ?? null;
    }

    private function tableBoundary(string $html, int $originStart, int $position): ?int
    {
        $before = substr($html, 0, $originStart);
        $opened = strripos($before, '<table');
        $closed = strripos($before, '</table');
        if ($opened === false || ($closed !== false && $closed > $opened)) {
            return null;
        }
        if (preg_match('~</?table(?=[\s/>])[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE, $position) !== 1) {
            return strlen($html);
        }

        return $match[0][1];
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function firstSourceClose(string $html, string $tag, int $position): ?array
    {
        if (
            preg_match(
                '~</' . preg_quote($tag, '~') . SourceLocations::RAW_CLOSER_TAIL . '~i',
                $html,
                $match,
                PREG_OFFSET_CAPTURE,
                $position,
            ) !== 1
        ) {
            return null;
        }
        $start = $match[0][1];

        return ['start' => $start, 'end' => $start + strlen($match[0][0])];
    }

    private function lastElementEnd(HtmlNode $node): int
    {
        $end = $node->isElement() ? $node->sourceEnd : -1;
        foreach ($node->children as $child) {
            $end = max($end, $this->lastElementEnd($child));
        }

        return $end;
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
