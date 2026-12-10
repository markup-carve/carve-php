<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\WriterInput;

/**
 * The array tree and the layout record the writer reads, for tests that build them from a parse.
 */
final class WriterTree
{
    /**
     * The tree without positions.
     *
     * @return array<string, mixed>
     */
    public static function of(Document|Node $root, bool $kinds = false): array
    {
        return (new ReadonlyInput(kinds: $kinds))->tree($root instanceof Node ? TypedTree::fromInternal($root, null) : $root);
    }

    /**
     * The tree of a read-back: each `pos` as `startOffset << 32 | endOffset`.
     *
     * @return array<string, mixed>
     */
    public static function withOffsets(Document|Node $root, string $source, bool $kinds = false): array
    {
        $tree = $root instanceof Node ? TypedTree::fromInternal($root, $source) : $root;

        return (new ReadonlyInput(kinds: $kinds, readBack: true))->tree($tree);
    }

    /**
     * The layout record of an engine parse, as the writer takes it.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|array<mixed>|null $record
     */
    public static function layout(Layout|array|null $record): ?Layout
    {
        return is_array($record) ? (new LayoutDecoder())->layout($record) : $record;
    }

    /**
     * The document the write calls take for a decoded tree, read as the writer reads it (no `astVersion` needed).
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|array<string, mixed> $tree
     */
    public static function document(Document|array $tree): Document
    {
        return is_array($tree) ? (new WriterInput())->document($tree) : $tree;
    }
}
