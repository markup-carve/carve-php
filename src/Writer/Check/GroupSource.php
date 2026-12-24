<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

/**
 * What a group's Stage B pass reads of the source the tree was parsed from: the layout of its nodes and its own text.
 *
 * @internal
 */
final class GroupSource
{
    /**
     * @param \Closure(): list<array<\MarkupCarve\Carve\Layout\LayoutNode>|null> $layouts The entries of the group in each
     *   layout the pass reads, their paths starting at the group; asked for only where the pass may be kept.
     * @param string|null $authored The whole authored source.
     * @param array{int|null, int|null} $span The byte span of the group in it.
     */
    public function __construct(
        private readonly Closure $layouts,
        private readonly ?string $authored,
        private readonly array $span,
    ) {
    }

    /**
     * Equal for groups whose passes read the same layout and text; null where the group has no place in the source.
     */
    public function print(): ?string
    {
        [$start, $end] = $this->span;
        if ($this->authored === null || $start === null || $end === null || $start < 0) {
            return null;
        }
        $nodes = [];
        foreach (($this->layouts)() as $at => $layout) {
            foreach ($layout ?? [] as $node) {
                // Ranges count from the group; any other place in the document keeps two groups apart.
                $nodes[$at][] = $node->withByteRange(
                    $node->startOffset === null ? null : $node->startOffset - $start,
                    $node->endOffset === null ? null : $node->endOffset - $start,
                );
            }
        }

        return hash('xxh128', serialize($nodes)) . substr($this->authored, $start, $end - $start);
    }
}
