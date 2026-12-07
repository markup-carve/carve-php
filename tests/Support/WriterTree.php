<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * The array tree the writer reads, for tests that build one from an engine parse.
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
}
