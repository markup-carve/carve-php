<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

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
        foreach ($this->clones as $clone) {
            $position = $this->firstSourcePosition($clone);
            if ($position === null) {
                continue;
            }
            $origin = null;
            foreach ($this->anchors as $candidate) {
                if ($candidate['attrs'] !== $clone->attrs || $candidate['start'] > $position || $candidate['end'] < $position) {
                    continue;
                }
                if ($origin === null || $candidate['start'] > $origin['start']) {
                    $origin = $candidate;
                }
            }
            if ($origin !== null) {
                $this->reports[spl_object_id($clone)] = [
                    'start' => $origin['start'],
                    'end' => $origin['end'],
                ];
            }
        }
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
