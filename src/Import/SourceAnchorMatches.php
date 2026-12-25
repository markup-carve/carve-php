<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use SplPriorityQueue;
use WeakMap;

/**
 * Explicit source anchors available to parser-created anchor clones.
 *
 * @phpstan-import-type TextIndex from \MarkupCarve\Carve\Import\SourceLocations
 *
 * @internal
 */
final class SourceAnchorMatches
{
    /**
     * @phpstan-var TextIndex|null
     *
     * @var array{byText: array<string, array{ranges: list<array{int, int}>, next: int}>,
     *     all: array{ranges: list<array{int, int, string}>, next: int}}|null
     */
    private ?array $fosteredIndex = null;

    /**
     * @var list<array{start: int, close: bool}>
     */
    private array $tableTokens = [];

    /**
     * @var list<array{start: int, end: int, parent: int|null}>
     */
    private array $tableIntervals = [];

    /**
     * @var array<string, list<array{start: int, end: int}>>
     */
    private array $sourceCloses = [];

    /**
     * @var array<string, array<int, true>>
     */
    private array $recognizedSourceCloses = [];

    /**
     * @var array<int, true>
     */
    private array $htmlCdataComments = [];

    /**
     * @var array<int, true>
     */
    private array $selfClosedSourceTags = [];

    /**
     * @var array<int, true>
     */
    private array $rawStarts = [];

    /**
     * @param array<int, true> $starts
     */
    public function setRawStarts(array $starts): void
    {
        $this->rawStarts = $starts;
    }

    /**
     * Original source anchors.
     *
     * @var list<array{node: \MarkupCarve\Carve\Import\HtmlNode, tag: string, attrs: array<string, string>,
     *     start: int, end: int, fromParagraph: bool}>
     */
    private array $anchors = [];

    /**
     * Cloned anchors awaiting source positions.
     *
     * @var list<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private array $clones = [];

    /**
     * Read during the whole import, while adapters drop nodes and create new ones: an object id would pass on.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, array{start: int, end: int}>
     */
    private WeakMap $reports;

    /**
     * @var list<array{node: \MarkupCarve\Carve\Import\HtmlNode, start: int, end: int}>
     */
    private array $originalAnchors = [];

    /**
     * Start and close of the original behind a clone, where known.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, array{start: int, close: int}>
     */
    private WeakMap $origins;

    /**
     * @var array<string, list<array{start: int, end: int}>>
     */
    private array $detachedCloses = [];

    public function __construct()
    {
        $this->reports = new WeakMap();
        $this->origins = new WeakMap();
    }

    /**
     * @param array<string, list<array{start: int, end: int}>> $closes
     */
    public function setDetachedCloses(array $closes): void
    {
        $this->detachedCloses = $closes;
        foreach ($closes as $tag => $ranges) {
            foreach ($ranges as $range) {
                $this->recognizedSourceCloses[$tag][$range['start']] = true;
            }
        }
    }

    /**
     * @param array<string, array<int, int>> $tokens
     * @param string $html
     */
    private function indexSourceTokens(array $tokens, string $html): void
    {
        foreach ($tokens as $tag => $positions) {
            if ($tag === '#comment') {
                for ($at = 0, $count = count($positions); $at + 3 < $count; $at += 4) {
                    $start = $positions[$at];
                    if (substr_compare($html, '<![CDATA[', $start, 9) === 0) {
                        $this->htmlCdataComments[$start] = true;
                    }
                }
            }
            if ($tag[0] === '#') {
                continue;
            }
            for ($at = 0, $count = count($positions); $at + 3 < $count; $at += 4) {
                if ($positions[$at + 1] === $positions[$at + 2] && $positions[$at + 2] === $positions[$at + 3]) {
                    $this->selfClosedSourceTags[$positions[$at]] = true;
                }
                $start = $positions[$at + 3];
                if (
                    $start < $positions[$at + 2]
                    && substr_compare($html, '</' . $tag, $start, strlen($tag) + 2, true) === 0
                ) {
                    $this->recognizedSourceCloses[$tag][$start] = true;
                }
            }
        }
    }

    public function noteOrigin(HtmlNode $node, int $start, int $close): void
    {
        $this->origins[$node] = ['start' => $start, 'close' => $close];
    }

    /**
     * A clone that reopens its closed original starts at the original's tag. One that the closer itself made, around
     * content from before that closer, starts with its content.
     */
    public function cloneStart(HtmlNode $node, int $contentStart): int
    {
        $origin = $this->origins[$node] ?? null;

        return $origin !== null && $contentStart >= $origin['close'] ? $origin['start'] : $contentStart;
    }

    public function remember(HtmlNode $node): void
    {
        $this->anchors[] = [
            'node' => $node,
            'tag' => $node->tag(),
            'attrs' => $node->attrs,
            'start' => $node->sourceStart,
            'end' => $node->sourceEnd,
            'fromParagraph' => $this->hasParagraphAncestor($node),
        ];
        $this->originalAnchors[] = [
            'node' => $node,
            'start' => $node->sourceStart,
            'end' => $node->sourceEnd,
        ];
    }

    public function finalizeOriginals(string $html): void
    {
        foreach ($this->originalAnchors as $original) {
            $at = $original['node']->sourceEnd;
            if (
                $at >= 0 && $at < $original['end'] && substr($html, $at, 2) !== '</'
                && !$this->hasParagraphAncestor($original['node'])
            ) {
                $this->reports[$original['node']] = ['start' => $original['start'], 'end' => $original['end']];
            }
        }
        $this->originalAnchors = [];
    }

    public function noteClone(HtmlNode $node): void
    {
        $this->clones[] = $node;
    }

    /**
     * @param string $html
     * @param array<string, array<int, int>> $tokens
     */
    public function matchClones(string $html, array $tokens): void
    {
        if ($this->clones === []) {
            return;
        }
        $this->indexSourceTokens($tokens, $html);
        $this->indexSource($html);
        $this->indexTableIntervals(strlen($html));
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
            $tagStarts[$anchor['tag']][] = ['start' => $anchor['start'], 'node' => $anchor['node']];
            $key = $anchor['tag'] . serialize($anchor['attrs']);
            if (isset($queries[$key])) {
                $groups[$key][] = ['start' => $anchor['start'], 'end' => $anchor['end'], 'fromParagraph' => $anchor['fromParagraph']];
            }
        }
        foreach ($tagStarts as &$starts) {
            usort($starts, $this->byStart(...));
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
     * @param list<array{start: int, node: \MarkupCarve\Carve\Import\HtmlNode}> $tagStarts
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
            /** @var array{start: int, end: int, fromParagraph: bool} $origin */
            $origin = $active->top();
            $parent = $clone['node']->parent;
            $end = $origin['end'];
            $nextOriginal = $this->nextOriginalStart($tagStarts, $position, $clone['node']);
            $tableLimit = $this->tableBoundary($origin['start'], $position);
            $limit = min($tableLimit ?? strlen($html), $nextOriginal ?? strlen($html));
            $close = $this->matchingClose($clone['node'], $position, $limit, $tableLimit !== null, $origin['fromParagraph']);
            if ($close !== null && $close['start'] < $limit) {
                $end = max($end, $close['end'], min($this->lastScopedEnd($clone['node']), $limit));
            } elseif ($position >= $origin['end']) {
                $textEnd = $this->fosteredContentEnd($clone['node'], $html, $origin['end'], $limit);
                $end = max($end, $textEnd ?? $end, min($this->lastElementEnd($clone['node']), $limit));
            }
            $this->reports[$clone['node']] = $parent !== null
                && !$origin['fromParagraph'] && $parent->sourceStart > $origin['start'] && $parent->sourceEnd >= $position
                ? ['start' => $parent->sourceStart, 'end' => $parent->sourceEnd]
                : ['start' => $origin['start'], 'end' => $end];
        }
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function matchingClose(HtmlNode $clone, int $position, int $limit, bool $inTable, bool $fromParagraph): ?array
    {
        $nestedEnd = $this->nestedSameTagEnd($clone);
        $close = $this->firstDetachedClose($clone->tag(), $position);
        if ($close !== null && $nestedEnd >= $close['end']) {
            $close = null;
        }
        if ($fromParagraph || ($inTable && ($close === null || $close['start'] >= $limit))) {
            $sourceClose = $this->firstSourceClose($clone->tag(), $position);
            if (
                $sourceClose !== null && $nestedEnd < $sourceClose['end']
                && ($close === null || $sourceClose['start'] < $close['start'])
            ) {
                $close = $sourceClose;
            }
        }

        return $close;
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
     * @param list<array{start: int, node: \MarkupCarve\Carve\Import\HtmlNode}> $starts
     * @param int $position
     * @param \MarkupCarve\Carve\Import\HtmlNode $clone
     */
    private function nextOriginalStart(array $starts, int $position, HtmlNode $clone): ?int
    {
        $left = 0;
        $right = count($starts);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($starts[$middle]['start'] <= $position) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }

        for ($count = count($starts); $left < $count; $left++) {
            $parent = $starts[$left]['node']->parent;
            while ($parent !== null && $parent !== $clone) {
                $parent = $parent->parent;
            }
            if ($parent !== $clone) {
                return $starts[$left]['start'];
            }
        }

        return null;
    }

    private function fosteredContentEnd(HtmlNode $clone, string $html, int $after, int $limit): ?int
    {
        $end = null;
        foreach ($clone->children as $child) {
            if ($child->isText()) {
                $found = $this->fosteredTextEnd($html, $child->name, $after, $limit);
                if ($found !== null) {
                    $end = $found;
                    $after = $found;
                }
            } elseif ($child->isElement()) {
                $found = $this->fosteredContentEnd($child, $html, $after, $limit);
                if ($found !== null) {
                    $end = $found;
                    $after = $found;
                }
            }
        }

        return $end;
    }

    private function fosteredTextEnd(string $html, string $text, int $after, int $limit): ?int
    {
        if ($text === '') {
            return null;
        }
        $this->fosteredIndex ??= SourceLocations::textTokenIndex($html, true, $this->rawStarts);
        $ranges = $this->fosteredIndex['byText'][$text]['ranges'] ?? [];
        $left = 0;
        $right = count($ranges);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($ranges[$middle][0] < $after) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }
        $range = $ranges[$left] ?? null;
        if ($range === null) {
            $entry = $this->fosteredIndex['all'];
            $range = SourceLocations::mergedTextRange($text, $after, $entry);
        }

        return $range !== null && $range[1] <= $limit ? $range[1] : null;
    }

    private function nestedSameTagEnd(HtmlNode $clone): int
    {
        $end = -1;
        foreach ($clone->children as $child) {
            if ($child->isElement($clone->tag())) {
                $end = max($end, $child->sourceEnd);
            }
            if ($child->isElement()) {
                $end = max($end, $this->nestedSameTagEnd($child));
            }
        }

        return $end;
    }

    private function hasParagraphAncestor(HtmlNode $node): bool
    {
        for ($parent = $node->parent; $parent !== null; $parent = $parent->parent) {
            if ($parent->isElement('p')) {
                return true;
            }
        }

        return false;
    }

    private function tableBoundary(int $originStart, int $position): ?int
    {
        $left = 0;
        $right = count($this->tableIntervals);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($this->tableIntervals[$middle]['start'] < $originStart) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }
        $at = $left === 0 ? null : $left - 1;
        while ($at !== null) {
            $table = $this->tableIntervals[$at];
            if ($table['start'] < $originStart && $table['end'] >= $position) {
                return $table['end'];
            }
            $at = $table['parent'];
        }

        return null;
    }

    private function indexTableIntervals(int $length): void
    {
        $stack = [];
        foreach ($this->tableTokens as $token) {
            if (!$token['close']) {
                $this->tableIntervals[] = [
                    'start' => $token['start'],
                    'end' => $length,
                    'parent' => $stack === [] ? null : end($stack),
                ];
                $stack[] = count($this->tableIntervals) - 1;
            } elseif ($stack !== []) {
                $at = array_pop($stack);
                $this->tableIntervals[$at]['end'] = $token['start'];
            }
        }
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function firstSourceClose(string $tag, int $position): ?array
    {
        $closes = $this->sourceCloses[$tag] ?? [];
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

    private function indexSource(string $html): void
    {
        $at = 0;
        $raw = null;
        $length = strlen($html);
        while ($at < $length) {
            if ($raw === 'plaintext') {
                break;
            }
            $pattern = $raw === null ? '~<!\[CDATA\[|' . SourceLocations::MARKUP_TOKEN . '~is'
                : '~</' . preg_quote($raw, '~') . SourceLocations::RAW_CLOSER_TAIL . '~i';
            if (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                break;
            }
            [$token, $start] = $match[0];
            $at = $start + strlen($token);
            if ($token === '<![CDATA[') {
                $at = $this->afterCdata($html, $start, $at, $length);

                continue;
            }
            if ($raw !== null) {
                $raw = null;
            } elseif (preg_match('~^<([A-Za-z][A-Za-z0-9:-]*)(?=[\s/>])~', $token, $opener) === 1) {
                $name = strtolower($opener[1]);
                if (isset($this->rawStarts[$start]) && !isset($this->selfClosedSourceTags[$start])) {
                    $raw = $name;
                }
            }
            if (preg_match('~^</\s*([A-Za-z][A-Za-z0-9:-]*)~', $token, $tag) === 1) {
                $name = strtolower($tag[1]);
                if (isset($this->recognizedSourceCloses[$name][$start])) {
                    $this->sourceCloses[$name][] = ['start' => $start, 'end' => $start + strlen($token)];
                    if ($name === 'table') {
                        $this->tableTokens[] = ['start' => $start, 'close' => true];
                    }
                }
            } elseif (preg_match('~^<table(?=[\s/>])~i', $token) === 1) {
                $this->tableTokens[] = ['start' => $start, 'close' => false];
            }
        }
    }

    private function afterCdata(string $html, int $start, int $at, int $length): int
    {
        $inHtml = isset($this->htmlCdataComments[$start]);
        $terminator = $inHtml ? '>' : ']]>';
        $end = strpos($html, $terminator, $at);

        return $end === false ? $length : $end + strlen($terminator);
    }

    private function lastElementEnd(HtmlNode $node): int
    {
        $end = $node->isElement() ? $node->sourceEnd : -1;
        foreach ($node->children as $child) {
            $end = max($end, $this->lastElementEnd($child));
        }

        return $end;
    }

    private function lastScopedEnd(HtmlNode $node): int
    {
        $end = $node->isElement() && isset(HtmlTagSets::PARAGRAPH_SCOPE[$node->tag()]) ? $node->sourceEnd : -1;
        foreach ($node->children as $child) {
            $end = max($end, $this->lastScopedEnd($child));
        }

        return $end;
    }

    /**
     * @param array{start: int} $a
     * @param array{start: int} $b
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
        $this->fosteredIndex = null;
        $this->tableTokens = [];
        $this->sourceCloses = [];
    }

    /**
     * @return array{start: int, end: int}|null
     */
    public function reportRange(HtmlNode $node): ?array
    {
        return $this->reports[$node] ?? null;
    }
}
