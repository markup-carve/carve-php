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
            $node->reportStart = $candidate->sourceStart;
            $node->reportEnd = $candidate->sourceEnd;

            return;
        }
    }
}
