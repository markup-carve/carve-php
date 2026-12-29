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
     * @param (\Closure(string): ?string)|null $path Gives the path of a node in the copy, null where the copy lacks it. None
     *   for a copy that holds no node with an entry.
     */
    public function __construct(private ?Closure $path = null)
    {
    }

    /**
     * The way of the nodes to their places in a copy of the copy.
     */
    public function then(?self $next): self
    {
        $first = $this->path;
        if ($next === null || $first === null) {
            return $this;
        }
        $second = $next->path;
        if ($second === null) {
            return $next;
        }

        return new self(static function (string $path) use ($first, $second): ?string {
            $moved = $first($path);

            return $moved === null ? null : $second($moved);
        });
    }

    public function of(?Layout $layout): ?Layout
    {
        if ($this->path === null) {
            return $layout?->withNodes([]);
        }

        return $layout?->withNodes(array_values(array_filter(array_map($this->entry(...), $layout->nodes))));
    }

    /**
     * The entry with its path and the paths of its wraps moved; null where the copy lacks one.
     */
    public function entry(LayoutNode $entry): ?LayoutNode
    {
        $path = $this->path === null ? null : ($this->path)($entry->path);
        if ($this->path === null || $path === null) {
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
