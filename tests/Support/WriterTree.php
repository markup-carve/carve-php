<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * The array tree and the layout record the writer reads, for tests that build them from an engine parse.
 */
final class WriterTree
{
    /**
     * The tree without positions.
     *
     * @return array<string, mixed>
     */
    public static function of(Node $root, bool $kinds = false): array
    {
        return (new ReadonlyInput(kinds: $kinds))->tree(TypedTree::fromInternal($root, null));
    }

    /**
     * The tree of a read-back: each `pos` as `startOffset << 32 | endOffset`.
     *
     * @return array<string, mixed>
     */
    public static function withOffsets(Node $root, string $source, bool $kinds = false): array
    {
        return (new ReadonlyInput(kinds: $kinds, readBack: true))->tree(TypedTree::fromInternal($root, $source));
    }

    /**
     * The layout record of an engine parse, as the writer takes it.
     *
     * @param array<mixed>|null $record
     */
    public static function layout(?array $record): ?Layout
    {
        return $record === null ? null : (new LayoutDecoder())->layout($record);
    }
}
