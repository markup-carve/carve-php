<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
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
            NodeType::LineBlock => $parent->contained($this->around(new LineBlock([$node->source()]), $node)),
            NodeType::DefinitionList => $parent->contained($this->definitions($node)),
            // In these a bullet, a bare dot or a marker of value 1 opens a list below a paragraph (C2-B-015).
            NodeType::ListItem, NodeType::DefinitionDescription, NodeType::Footnote => $this->listed($node, $parent->node),
            default => $this->around(new BlockQuote([$node->block()]), $node),
        };
    }

    /**
     * What a cell or paragraph of plain words and its containers are made of, or null for another block. Two blocks with
     * one key are written and read back alike.
     */
    public function wordsKey(): ?string
    {
        $words = $this->parent === null ? null : $this->words();

        return $words === null ? null : $this->place() . "\n" . $words;
    }

    private function words(): ?string
    {
        $source = $this->node->source();
        $texts = $this->node->children();
        if ($source instanceof TableCell) {
            $texts = count($texts) === 1 ? $texts[0]->children() : [];
        }
        $value = count($texts) === 1 ? $texts[0]->value ?? '' : '';
        if (preg_match('%^[a-zA-Z0-9]++(?: [a-zA-Z0-9]++)*+$%D', $value) !== 1) {
            return null;
        }
        $plain = $source instanceof TableCell
            ? new TableCell([new CellParagraph([new Text($value)])], $source->header) : new Paragraph([new Text($value)]);

        // Any other field, as an attribute or a caption, makes the two differ.
        return $source == $plain ? ($plain instanceof TableCell && $plain->header ? '=' : '') . $value : null;
    }

    /**
     * The containers `contained()` makes.
     */
    private function place(): string
    {
        if ($this->parent === null) {
            return '';
        }
        $container = $this->parent->node->source();
        $first = $container instanceof ListItem && $this->at === 0 ? serialize($container->task) : '';

        return $this->parent->place() . '/' . $this->parent->node->type . $first;
    }

    private function around(ReadonlyNode $container, Node ...$children): Node
    {
        return Node::around($container, array_values($children));
    }

    private function cellTable(Node $cell): Node
    {
        $row = $this->around(new TableRow([$cell->source()]), $cell);
        $body = $this->around(new TableBody([$row->source()]), $row);

        return $this->around(new Table([$body->source()], [new TableColumn()]), $body);
    }

    private function definitions(Node $node): Node
    {
        $filler = $node->filler();
        $description = $this->around(new DefinitionDescription([$filler->block()]), $filler);

        return $this->around(new DefinitionList([$node->source(), $description->source()]), $node, $description);
    }

    private function listed(Node $node, Node $parent): Node
    {
        $own = $parent->source();
        $filler = $node->filler();
        $item = $own instanceof ListItem && $this->at === 0
            ? $this->around(new ListItem([$node->block()], $own->task), $node)
            : $this->around(new ListItem([$filler->block(), $node->block()]), $filler, $node);

        return $this->around(new ListNode([$item->source()], new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Tight), $item);
    }
}
