<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell as ClosedCell;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Utf8;

/**
 * Finalizes ordinary pipe rows directly from the block parser's row records.
 *
 * @internal
 */
final class TypedTableFactory
{
    public function __construct(private ?TreeEncoder $positions, private TypedInlineFactory $inlines)
    {
    }

    public function create(Frame $frame): Table
    {
        if ($frame->attrs !== null || $frame->delimited !== '') {
            throw new LogicException('Typed table attributes and delimited rows are not implemented');
        }
        $head = [];
        $body = [];
        $pendingComments = [];
        $trailing = [];
        $width = 0;
        $readingHead = true;
        foreach ($frame->rows as $item) {
            if (!$item->isRow) {
                $pendingComments[] = new Comment(
                    'line',
                    Utf8::repairIfNeeded($item->value),
                    pos: $this->positions?->typedPosition($item->start, $item->end),
                );

                continue;
            }
            if ($pendingComments !== []) {
                if ($head !== [] && $readingHead) {
                    array_push($head, ...$pendingComments);
                } elseif ($body !== []) {
                    array_push($body, ...$pendingComments);
                } else {
                    array_push($trailing, ...$pendingComments);
                }
                $pendingComments = [];
            }
            $this->checkRow($item);
            $width = max($width, count($item->cells));
            $row = $this->row($item);
            if ($readingHead && $this->isHeader($item)) {
                $head[] = $row;
            } else {
                $readingHead = false;
                $body[] = $row;
            }
        }
        array_push($trailing, ...$pendingComments);
        $groups = [];
        if ($head !== []) {
            $groups[] = new TableHead($head, pos: $this->groupPosition($head));
        }
        if ($body !== []) {
            $groups[] = new TableBody($body, pos: $this->groupPosition($body));
        }
        array_push($groups, ...$trailing);
        $columns = [];
        for ($at = 0; $at < $width; $at++) {
            $columns[] = new TableColumn();
        }

        return new Table($groups, $columns, pos: $this->positions?->typedPosition($frame->start, $frame->end));
    }

    private function checkRow(TableItem $item): void
    {
        if ($item->attrs !== null || $item->cont !== []) {
            throw new LogicException('Typed table row attributes and continuations are not implemented');
        }
        foreach ($item->cells as $cell) {
            if (
                $cell->attrs !== null || $cell->mark !== '' || $cell->align !== null || $cell->valign !== null
                || $cell->colspan !== 1 || $cell->rowspan !== 1
            ) {
                throw new LogicException('Typed table cell metadata and spans are not implemented');
            }
        }
    }

    private function isHeader(TableItem $item): bool
    {
        if ($item->cells === []) {
            return false;
        }
        foreach ($item->cells as $cell) {
            if (!$cell->header) {
                return false;
            }
        }

        return true;
    }

    private function row(TableItem $item): TableRow
    {
        $children = [];
        foreach ($item->cells as $cell) {
            $children[] = $this->cell($cell);
        }

        return new TableRow($children, pos: $this->positions?->typedPosition($item->start, $item->end));
    }

    private function cell(TableCell $cell): ClosedCell
    {
        $paragraph = new CellParagraph([]);
        if ($cell->ce > $cell->cs) {
            $content = new Frame(Frame::PARAGRAPH, $cell->cs);
            $content->spans = [$cell->cs, $cell->ce];
            $paragraph = new CellParagraph(
                children: $this->inlines->plainInline($content),
                pos: $this->positions?->typedPosition($cell->cs, $cell->ce),
            );
        }

        return new ClosedCell(
            children: [$paragraph],
            header: $cell->header,
            pos: $this->positions?->typedPosition($cell->start, $cell->end),
        );
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $rows
     */
    private function groupPosition(array $rows): ?Position
    {
        $first = $rows[0]->pos;
        $last = $rows[count($rows) - 1]->pos;
        if ($first === null || $last === null) {
            return null;
        }

        return $this->positions?->typedPosition($first->startOffset, $last->endOffset);
    }
}
