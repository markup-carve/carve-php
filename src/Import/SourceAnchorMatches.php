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
     * @var array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private array $anchors = [];

    /**
     * @var array<int, array{start: int, end: int}>
     */
    private array $reports = [];

    public function remember(HtmlNode $node): void
    {
        $this->anchors[] = $node;
    }

    public function match(HtmlNode $node): void
    {
        for ($i = count($this->anchors) - 1; $i >= 0; $i--) {
            $candidate = $this->anchors[$i];
            if ($candidate->attrs !== $node->attrs) {
                continue;
            }
            $this->reports[spl_object_id($node)] = [
                'start' => $candidate->sourceStart,
                'end' => $candidate->sourceEnd,
            ];

            return;
        }
    }

    public function clearAnchors(): void
    {
        $this->anchors = [];
    }

    /**
     * @return array{start: int, end: int}|null
     */
    public function reportRange(HtmlNode $node): ?array
    {
        return $this->reports[spl_object_id($node)] ?? null;
    }
}
