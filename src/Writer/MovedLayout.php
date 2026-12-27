<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;

/**
 * The layout record of a tree for a changed copy of it.
 *
 * @phpstan-type TreeWrite = \Closure(\MarkupCarve\Carve\Ast\Node\Document, self|null): \MarkupCarve\Carve\Writer\WriteResult
 *   Writes a tree, or a copy of it with the way of its nodes to their places.
 * @phpstan-type SpelledWrite = \Closure(\MarkupCarve\Carve\Ast\Node\Document, self): \MarkupCarve\Carve\Writer\ReadWrite
 *
 * @internal
 */
final readonly class MovedLayout
{
    /**
     * @param \Closure(string): ?string $path Gives the path of a node in the copy, null where the copy lacks it.
     */
    public function __construct(private Closure $path)
    {
    }

    public function of(?Layout $layout): ?Layout
    {
        return $layout?->withNodes(array_values(array_filter(array_map($this->entry(...), $layout->nodes))));
    }

    /**
     * The entry with its path and the paths of its wraps moved; null where the copy lacks one.
     */
    public function entry(LayoutNode $entry): ?LayoutNode
    {
        $path = ($this->path)($entry->path);
        if ($path === null) {
            return null;
        }
        $wraps = $entry->wraps;
        if ($wraps === null) {
            return $path === $entry->path ? $entry : $entry->withPath($path);
        }
        foreach ($wraps as $i => $wrap) {
            $moved = ($this->path)($wrap->path);
            if ($moved === null) {
                return null;
            }
            $wraps[$i] = new LayoutWrap($wrap->line, $moved, $wrap->offset, $wrap->row, $wrap->col);
        }

        return $entry->withPath($path)->withWraps($wraps);
    }
}
