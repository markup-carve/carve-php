<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\Check\Node as CheckNode;
use MarkupCarve\Carve\Writer\ReadbackPrint;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\WriterInput;

/**
 * Readonly trees for tests that build their input as decoded arrays: the writer reads only readonly nodes (#6658).
 */
final class ReadonlyTree
{
    /**
     * The readonly document of a decoded tree whose kinds are names or `NodeType` cases.
     *
     * @param array<string, mixed> $tree
     */
    public static function document(array $tree): Document
    {
        return (new WriterInput())->document($tree);
    }

    /**
     * The readonly node of a decoded block.
     *
     * @param array<string, mixed> $block
     */
    public static function block(array $block): Node
    {
        return self::document(['type' => NodeType::Document, 'children' => [$block]])->children[0];
    }

    /**
     * The readonly nodes of decoded inlines, as the children of one paragraph.
     *
     * @param array<array<string, mixed>> $inlines
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public static function inlines(array $inlines): array
    {
        $paragraph = self::block(['type' => NodeType::Paragraph, 'children' => $inlines]);

        /** @var array<int, \MarkupCarve\Carve\Ast\Node> */
        return $paragraph->children ?? [];
    }

    /**
     * The `Check\Node` view of a written tree, as the writer's group passes make it.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|array<string, mixed> $tree
     */
    public static function written(Document|array $tree): CheckNode
    {
        return self::writtenNode($tree instanceof Document ? $tree : self::document($tree));
    }

    /**
     * The `Check\Node` view of one written readonly node.
     */
    public static function writtenNode(Node $node): CheckNode
    {
        return CheckNode::mirrorReadonly(
            $node,
            new ReadbackPrint(new ReadonlyInput(kinds: true, positions: false, nodeIds: false), written: true),
        );
    }
}
