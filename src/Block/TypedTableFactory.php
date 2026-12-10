<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Enum\TableVerticalAlign;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell as ClosedCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Utf8;
use function array_slice;
use function count;
use function strlen;

/**
 * Finalizes ordinary pipe rows directly from the block parser's row records.
 *
 * @internal
 */
final class TypedTableFactory
{
    /**
     * @var array<int, array{0: int, 1: int}>
     */
    private array $joinedRowRanges = [];

    public function __construct(
        private ?TypedPositions $positions,
        private TypedInlineFactory $inlines,
        private ?TypedFindings $findings = null,
        private ?LayoutFacts $layout = null,
    ) {
    }

    public function create(Frame $frame): Table
    {
        $this->joinedRowRanges = [];
        $this->checkTable($frame);
        $rows = [];
        foreach ($frame->rows as $item) {
            if ($item->isRow) {
                $rows[] = $item;
            }
        }
        $headCount = TableBuilder::count($frame->attrs, 'header-rows');
        $footCount = TableBuilder::count($frame->attrs, 'footer-rows');
        $spans = new TypedTableSpans();
        $emptyBody = $footCount !== null
            && (new TypedTableBodyPlan($frame->attrs, 0))->sections() === [];
        $spans->configure($rows, $headCount, $footCount, $emptyBody);
        $bodyPlan = new TypedTableBodyPlan($frame->attrs, $spans->footStart() - $spans->headRows());
        $spans->prepare($rows, $bodyPlan->starts($spans->headRows()));
        [$groups, $width] = $this->groups($frame, $spans->headRows(), $spans->footStart(), $bodyPlan->sections());
        $columns = $this->columns($width, $frame->attrs, new TypedTableAlignment($groups));
        $bodyPlan->consume();
        if ($headCount !== null) {
            $frame->attrs?->removeExact('header-rows');
        }
        if ($footCount !== null) {
            $frame->attrs?->removeExact('footer-rows');
        }
        $this->layout?->add(NodeType::Table, $frame->start, $frame->end, ['sourceFormat' => 'pipe']);

        return new Table(
            $groups,
            $columns,
            attrs: $frame->attrs?->finishTyped(),
            pos: $this->positions?->typedPosition($frame->start, $frame->end),
            lang: $frame->attrs?->lang,
        );
    }

    public function delimited(Frame $frame, string $body): Table
    {
        $reader = new TypedDelimitedRecords($body, $frame->delimited);
        $records = $reader->rows();
        if ($reader->malformedAt !== null) {
            $frame->findings[] = [
                'delimited-table-malformed',
                $this->bodySourceOffset($frame, $reader->malformedAt),
            ];
        }
        $total = count($records);
        $declaredHead = TableBuilder::count($frame->attrs, 'header-rows');
        $head = min($declaredHead ?? 1, $total);
        $declaredFoot = TableBuilder::count($frame->attrs, 'footer-rows');
        $footStart = $declaredFoot === null || $declaredFoot <= 0
            ? $total : max($head, $total - $declaredFoot);
        $width = 0;
        $rows = [];
        foreach ($records as $at => $fields) {
            $width = max($width, count($fields));
            $rows[] = $this->recordRow($fields, $at < $head);
        }
        $plan = new TypedTableBodyPlan($frame->attrs, $footStart - $head);
        $groups = $this->recordGroups($rows, $head, $footStart, $plan->sections());
        $columns = $this->columns($width, $frame->attrs, new TypedTableAlignment($groups));
        $plan->consume();
        $frame->attrs?->removeExact('table');
        if ($declaredHead !== null) {
            $frame->attrs?->removeExact('header-rows');
        }
        if ($declaredFoot !== null) {
            $frame->attrs?->removeExact('footer-rows');
        }
        $this->delimitedFacts($frame, $declaredHead !== null ? $head : null);

        return new Table(
            $groups,
            $columns,
            attrs: $frame->attrs?->finishTyped(),
            pos: $this->positions?->typedPosition($frame->start, $frame->end),
            lang: $frame->attrs?->lang,
        );
    }

    /**
     * C2-L-023, C2-L-057: the format of a delimited table and the header rows it declares.
     */
    private function delimitedFacts(Frame $frame, ?int $headerRows): void
    {
        $facts = ['sourceFormat' => $frame->delimited === ',' ? 'csv' : 'tsv'];
        if ($headerRows !== null) {
            $facts['headerRows'] = $headerRows;
        }
        $this->layout?->add(NodeType::Table, $frame->start, $frame->end, $facts);
    }

    private function bodySourceOffset(Frame $frame, int $offset): int
    {
        for ($at = 0, $count = count($frame->spans); $at + 1 < $count; $at += 2) {
            $length = $frame->spans[$at + 1] - $frame->spans[$at];
            if ($offset <= $length) {
                return $frame->spans[$at] + $offset;
            }
            $offset -= $length + 1;
        }

        return $frame->start;
    }

    /**
     * @param list<string> $fields
     * @param bool $header
     */
    private function recordRow(array $fields, bool $header): TableRow
    {
        $cells = [];
        foreach ($fields as $field) {
            $value = Utf8::repairIfNeeded($field);
            $children = $value === '' ? [] : [new Text($value)];
            $cells[] = new ClosedCell([new CellParagraph($children)], $header);
        }

        return new TableRow($cells);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow> $rows
     * @param int $head
     * @param int $footStart
     * @param list<array{rows: int, headers: int, columns: int|null}>|null $plan
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function recordGroups(array $rows, int $head, int $footStart, ?array $plan): array
    {
        $groups = [];
        if ($head > 0) {
            $groups[] = new TableHead(array_slice($rows, 0, $head));
        }
        $body = array_slice($rows, $head, $footStart - $head);
        if ($plan !== null) {
            array_push($groups, ...$this->splitBodies($body, $plan));
        } elseif ($body !== []) {
            $groups[] = new TableBody($body);
        }
        if ($footStart < count($rows)) {
            $groups[] = new TableFoot(array_slice($rows, $footStart));
        }

        return $groups;
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param int $headCount
     * @param int $footStart
     * @param list<array{rows: int, headers: int, columns: int|null}>|null $plan
     *
     * @return array{list<\MarkupCarve\Carve\Ast\Node>, int}
     */
    private function groups(Frame $frame, int $headCount, int $footStart, ?array $plan): array
    {
        $state = $this->scanGroups($frame, $headCount, $footStart);

        return [$this->assembleGroups($state, $plan), $state->width];
    }

    private function scanGroups(Frame $frame, int $headCount, int $footStart): TypedTableGroupState
    {
        $state = new TypedTableGroupState();
        foreach ($frame->rows as $item) {
            if (!$item->isRow) {
                $comment = new Comment(
                    CommentForm::Line,
                    Utf8::repairIfNeeded($item->value),
                    pos: $this->positions?->typedPosition($item->start, $item->end),
                );
                if ($this->precedesContinuation($item, $state->lastRow)) {
                    $this->appendContinuationComment(
                        $comment,
                        $state->rowIndex,
                        $headCount,
                        $footStart,
                        $state->head,
                        $state->body,
                        $state->foot,
                    );
                } else {
                    $state->pendingComments[] = $comment;
                }

                continue;
            }
            $this->flushPendingComments($state);
            $this->checkRow($item);
            $state->width = max($state->width, count($item->cells));
            $row = $this->row($item);
            if ($state->rowIndex < $headCount) {
                $state->head[] = $row;
            } elseif ($state->rowIndex >= $footStart) {
                $state->foot[] = $row;
            } else {
                $state->body[] = $row;
            }
            $state->lastRow = $item;
            $state->rowIndex++;
        }
        array_push($state->trailing, ...$state->pendingComments);

        return $state;
    }

    private function flushPendingComments(TypedTableGroupState $state): void
    {
        if ($state->pendingComments === []) {
            return;
        }
        if ($state->foot !== []) {
            array_push($state->foot, ...$state->pendingComments);
        } elseif ($state->body !== []) {
            array_push($state->body, ...$state->pendingComments);
        } elseif ($state->head !== []) {
            array_push($state->head, ...$state->pendingComments);
        } else {
            array_push($state->trailing, ...$state->pendingComments);
        }
        $state->pendingComments = [];
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedTableGroupState $state
     * @param list<array{rows: int, headers: int, columns: int|null}>|null $plan
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function assembleGroups(TypedTableGroupState $state, ?array $plan): array
    {
        $groups = [];
        if ($state->head !== []) {
            $groups[] = new TableHead($state->head, pos: $this->groupPosition($state->head));
        }
        if ($plan !== null && $state->body === [] && $state->foot === []) {
            array_push($groups, ...$state->trailing);
            $state->trailing = [];
        }
        if ($plan !== null) {
            array_push($groups, ...$this->splitBodies($state->body, $plan));
        } elseif ($state->body !== []) {
            $groups[] = new TableBody($state->body, pos: $this->groupPosition($state->body));
        }
        if ($state->foot !== []) {
            $groups[] = new TableFoot($state->foot, pos: $this->groupPosition($state->foot));
        }
        array_push($groups, ...$state->trailing);

        return $groups;
    }

    private function precedesContinuation(TableItem $comment, ?TableItem $row): bool
    {
        return $row !== null && $row->continuationEnd > $row->end
            && $comment->start < $row->continuationEnd;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Comment $comment
     * @param int $rowIndex
     * @param int $headCount
     * @param int $footStart
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment> $head
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment> $body
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment> $foot
     */
    private function appendContinuationComment(
        Comment $comment,
        int $rowIndex,
        int $headCount,
        int $footStart,
        array &$head,
        array &$body,
        array &$foot,
    ): void {
        if ($rowIndex <= $headCount) {
            $head[] = $comment;
        } elseif ($rowIndex > $footStart) {
            $foot[] = $comment;
        } else {
            $body[] = $comment;
        }
    }

    private function checkTable(Frame $frame): void
    {
        if ($frame->delimited !== '') {
            throw new LogicException('Typed delimited rows are not implemented');
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment> $children
     * @param list<array{rows: int, headers: int, columns: int|null}> $plan
     *
     * @return list<\MarkupCarve\Carve\Ast\Generated\TableBody>
     */
    private function splitBodies(array $children, array $plan): array
    {
        $parts = array_fill(0, count($plan), []);
        $index = 0;
        $inBody = 0;
        $last = count($plan) - 1;
        foreach ($children as $child) {
            if ($child instanceof TableRow) {
                while ($index < $last && $inBody >= $plan[$index]['rows'] + $plan[$index]['headers']) {
                    $index++;
                    $inBody = 0;
                }
                if ($inBody < $plan[$index]['headers']) {
                    $child = $this->headerRow($child);
                }
                $inBody++;
            }
            $parts[$index][] = $child;
        }
        $bodies = [];
        foreach ($plan as $at => $section) {
            $part = $parts[$at];
            $bodies[] = new TableBody(
                $part,
                rowHeadColumns: $section['columns'],
                pos: $part === [] ? null : $this->groupPosition($part),
            );
        }

        return $bodies;
    }

    private function headerRow(TableRow $row): TableRow
    {
        $cells = [];
        foreach ($row->children as $cell) {
            if ($cell instanceof ClosedCell && $cell->span === null) {
                $header = $cell->withHeader(true);
                if ($cell->attrs?->id !== null) {
                    $this->findings?->replaced($cell, $header);
                }
                $cell = $header;
            }
            $cells[] = $cell;
        }

        $closed = $row->withChildren($cells);
        if ($row->attrs?->id !== null) {
            $this->findings?->replaced($row, $closed);
        }
        if (isset($this->joinedRowRanges[spl_object_id($row)])) {
            $this->joinedRowRanges[spl_object_id($closed)] = $this->joinedRowRanges[spl_object_id($row)];
        }

        return $closed;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Generated\TableColumn>
     */
    private function columns(int $width, ?Attrs $attrs, TypedTableAlignment $alignment): array
    {
        $alignList = $this->columnEntries($attrs, 'aligns');
        $valignList = $this->columnEntries($attrs, 'valigns');
        $widthList = $this->columnEntries($attrs, 'widths');
        $columns = [];
        for ($at = 0; $at < $width; $at++) {
            $align = trim($alignList[$at] ?? '', " \t");
            $valign = trim($valignList[$at] ?? '', " \t");
            $rawWidth = trim($widthList[$at] ?? '', " \t");
            $columns[] = $alignment->column(
                $at,
                $align === '' ? null : TableAlign::from($align),
                $valign === '' ? null : TableVerticalAlign::from($valign),
                $rawWidth === '' ? null : (float)$rawWidth / 100,
            );
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function columnEntries(?Attrs $attrs, string $key): array
    {
        $value = $attrs?->exact($key);
        if ($attrs === null || $value === null) {
            return [];
        }
        $valid = match ($key) {
            'aligns' => TableBuilder::validList($value, false),
            'valigns' => TableBuilder::validValigns($value),
            'widths' => TableBuilder::validList($value, true),
            default => false,
        };
        if (!$valid) {
            return [];
        }
        $attrs->removeExact($key);

        return explode(',', $value);
    }

    private function checkRow(TableItem $item): void
    {
        foreach ($item->cells as $cell) {
            if (!$cell->joined && count($cell->lines) > 2) {
                throw new LogicException('Typed table cell fragments are invalid');
            }
        }
    }

    private function row(TableItem $item): TableRow
    {
        $children = [];
        foreach ($item->cells as $cell) {
            $children[] = $this->cell($cell);
        }

        // Positional, as for cells: named arguments that skip defaults take a slower call path.
        $row = new TableRow(
            $children,
            $item->attrs?->finishTyped(),
            null,
            $item->cont === [] ? $this->positions?->typedPosition($item->start, $item->end) : null,
            null,
            null,
            null,
            $item->attrs?->lang,
        );
        if ($item->cont !== []) {
            $this->joinedRowRanges[spl_object_id($row)] = [$item->start, max($item->end, $item->continuationEnd)];
            // C2-L-013, C2-L-019: the range from the row to its last continuation row.
            $this->layout?->addUnplaced($row, [
                'continuationLines' => count($item->cont),
                'startByte' => $item->start,
                'endByte' => max($item->end, $item->continuationEnd),
            ]);
        }
        if ($item->attrs?->id !== null) {
            $this->findings?->authoredNode($row, $item->attrs, $item->start, $item->end);
        }

        return $row;
    }

    private function cell(TableCell $cell): ClosedCell
    {
        if ($cell->span !== '') {
            return new ClosedCell(
                [],
                false,
                span: TableCellSpan::from($cell->span),
                pos: $this->positions?->typedPosition($cell->start, $cell->end),
            );
        }
        $joins = [];
        $paragraph = $this->cellParagraph($cell, $joins);
        // Positional: this runs once per cell.
        $closed = new ClosedCell(
            [$paragraph],
            $cell->header,
            null,
            $cell->colspan > 1 ? $cell->colspan : null,
            $cell->rowspan > 1 ? $cell->rowspan : null,
            $cell->align === null ? null : TableAlign::from($cell->align),
            $cell->valign === null ? null : TableVerticalAlign::from($cell->valign),
            $cell->attrs?->finishTyped(),
            null,
            $cell->joined || $cell->start < 0 || $cell->end < $cell->start
                ? null : $this->positions?->typedPosition($cell->start, $cell->end),
            null,
            null,
            null,
            $cell->attrs?->lang,
        );
        if ($cell->attrs?->id !== null) {
            $this->findings?->authoredNode($closed, $cell->attrs, $cell->start, $cell->end);
        }
        if ($cell->joined && $this->layout !== null) {
            $this->joinedCellFacts($cell, $closed, $paragraph, $joins);
        }

        return $closed;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     * @param array<int, array{int, int}> $joins
     *
     * @return \MarkupCarve\Carve\Ast\Generated\CellParagraph
     */
    private function cellParagraph(TableCell $cell, array &$joins): CellParagraph
    {
        if ($cell->joined) {
            return new CellParagraph($this->joinedInline($cell, $joins));
        }
        if ($cell->ce > $cell->cs) {
            $children = $cell->inline === null
                ? $this->inlines->plainInline([$cell->cs, $cell->ce], mode: Scanner::CELL) : $this->inlines->drain($cell->inline);
            $cell->inline = null;

            return new CellParagraph(
                $children,
                null,
                null,
                $this->positions?->typedPosition($cell->cs, $cell->ce),
            );
        }

        return new CellParagraph([]);
    }

    /**
     * C2-L-013, C2-L-020: the range of a joined cell and where each row's fragment starts in its paragraph.
     *
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     * @param \MarkupCarve\Carve\Ast\Generated\TableCell $closed
     * @param \MarkupCarve\Carve\Ast\Generated\CellParagraph $paragraph
     * @param array<int, array{int, int}> $joins
     */
    private function joinedCellFacts(TableCell $cell, ClosedCell $closed, CellParagraph $paragraph, array $joins): void
    {
        $wraps = [];
        foreach ($joins as $pair => [$child, $offset]) {
            [$line, $row, $col] = $cell->wrapAt[$pair] + [0, 0, 0];
            if ($line > 0) {
                $wraps[] = ['line' => $line, 'child' => $child, 'offset' => $offset, 'row' => $row, 'col' => $col];
            }
        }
        $this->layout?->addUnplaced($paragraph, [
            'spansRows' => $cell->rowspan > 1,
            'spansCols' => $cell->colspan > 1,
            'cellWraps' => $wraps,
        ]);
        $this->layout?->addUnplaced($closed, [
            'startByte' => $cell->start,
            'contentEnd' => $cell->lines === [] ? $cell->end : max($cell->lines),
        ]);
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     * @param array<int, array{int, int}> $joins Per fragment line, the child and the offset in its value where it starts.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function joinedInline(TableCell $cell, array &$joins = []): array
    {
        $children = [];
        for ($at = 0, $count = count($cell->lines); $at + 1 < $count; $at += 2) {
            $start = $cell->lines[$at];
            $end = $cell->lines[$at + 1];
            $nodes = $this->inlines->plainInline([$start, $end], mode: Scanner::CELL);
            if ($nodes === []) {
                continue;
            }
            if ($children !== []) {
                $this->appendJoined($children, new Text(' '));
                $last = $children[count($children) - 1];
                $joins[intdiv($at, 2)] = [count($children) - 1, $last instanceof Text ? strlen($last->value) : 0];
            } else {
                // C2-L-048: content that starts in a continuation row has no joining space.
                $joins[intdiv($at, 2)] = [0, 0];
            }
            foreach ($nodes as $node) {
                $this->appendJoined($children, $node);
            }
        }

        return $children;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     */
    private function appendJoined(array &$children, InlineContent $node): void
    {
        $last = count($children) - 1;
        $prior = $children[$last] ?? null;
        if (!$prior instanceof Text || !$node instanceof Text) {
            $children[] = $node;

            return;
        }
        $position = $prior->pos !== null && $node->pos !== null
            && $prior->pos->endOffset === $node->pos->startOffset
                ? $this->positions?->typedPosition(
                    $this->positions->local($prior->pos->startOffset),
                    $this->positions->local($node->pos->endOffset),
                ) : null;
        $children[$last] = $prior->withValue($prior->value . $node->value)->withPos($position);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment> $rows
     */
    private function groupPosition(array $rows): ?Position
    {
        $start = null;
        $end = null;
        foreach ($rows as $row) {
            $range = $this->rowRange($row);
            if ($range === null) {
                continue;
            }
            $start = $start === null ? $range[0] : min($start, $range[0]);
            $end = $end === null ? $range[1] : max($end, $range[1]);
        }

        return $start === null ? null : $this->positions?->typedPosition($start, $end);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function rowRange(TableRow|Comment $node): ?array
    {
        if ($node->pos !== null && $this->positions !== null) {
            return [$this->positions->local($node->pos->startOffset), $this->positions->local($node->pos->endOffset)];
        }

        return $this->joinedRowRanges[spl_object_id($node)] ?? null;
    }
}
