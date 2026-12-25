<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;

/**
 * A block or table cell to read alone, and its place in its container (C2-W-088).
 *
 * @internal
 */
final readonly class LoneBlock
{
    public function __construct(public Node $node, private ?self $parent = null, private int $at = 0)
    {
    }

    /**
     * `$node`, this block or its form without blocks, in containers that read its lines as its own do: a definition list
     * or line block in its own place, a list item, where only the first block can start with a task box (C2-B-046), or a
     * quote.
     */
    public function contained(Node $node): Node
    {
        $parent = $this->parent;
        if ($parent === null) {
            return $node;
        }

        return match ($parent->node->kind) {
            NodeType::Table => $parent->contained($this->cellTable($node)),
            NodeType::LineBlock => $parent->contained(self::around(new LineBlock([$node->source()]), $node)),
            NodeType::DefinitionList => $parent->contained($this->definitions($node)),
            // In these a bullet, a bare dot or a marker of value 1 opens a list below a paragraph (C2-B-015).
            NodeType::ListItem, NodeType::DefinitionDescription, NodeType::Footnote => $this->listed($node, $parent->node),
            default => self::around(new BlockQuote([$node->block()]), $node),
        };
    }

    private static function around(ReadonlyNode $container, Node ...$children): Node
    {
        return Node::around($container, array_values($children));
    }

    private function cellTable(Node $cell): Node
    {
        $row = self::around(new TableRow([$cell->source()]), $cell);
        $body = self::around(new TableBody([$row->source()]), $row);

        return self::around(new Table([$body->source()], [new TableColumn()]), $body);
    }

    private function definitions(Node $node): Node
    {
        $filler = Node::filler();
        $description = self::around(new DefinitionDescription([$filler->block()]), $filler);

        return self::around(new DefinitionList([$node->source(), $description->source()]), $node, $description);
    }

    private function listed(Node $node, Node $parent): Node
    {
        $own = $parent->source();
        $filler = Node::filler();
        $item = $own instanceof ListItem && $this->at === 0
            ? self::around(new ListItem([$node->block()], $own->task), $node)
            : self::around(new ListItem([$filler->block(), $node->block()]), $filler, $node);

        return self::around(new ListNode([$item->source()], new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Tight), $item);
    }
}
