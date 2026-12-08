<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Json\TypedTree;

/**
 * The writer's one input form: a decoded tree becomes its readonly `Document` at the entry.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class WriterInput
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree A readonly tree, or a decoded one whose
     *   kinds are names or `NodeType` cases.
     */
    public static function node(Node|array $tree): Node
    {
        return $tree instanceof Node ? $tree : self::document($tree);
    }

    /**
     * The readonly document of a decoded tree whose kinds are names or `NodeType` cases.
     *
     * @param array<string, DecodedValue> $tree
     */
    public static function document(array $tree): Document
    {
        // `consumeArray()` empties what it reads; a copy built item by item shares no reference with the caller's tree.
        $copy = self::detached($tree);
        // The array writer never read `astVersion`, so a decoded tree without one still writes.
        $copy['astVersion'] ??= AstVersion::CURRENT;

        return TypedTree::consumeArray($copy);
    }

    /**
     * @param array<DecodedValue> $value
     *
     * @return array<DecodedValue>
     */
    private static function detached(array $value): array
    {
        $copy = [];
        foreach ($value as $key => $item) {
            $copy[$key] = is_array($item) ? self::detached($item) : $item;
        }

        return $copy;
    }
}
