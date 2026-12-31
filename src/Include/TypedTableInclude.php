<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Block\TypedInlineFactory;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Block\TypedTableFactory;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use function array_slice;
use function count;
use function is_array;
use function is_string;
use function strlen;

/**
 * The table a delimited include builds on the typed parse (C2-N-031 to C2-N-034): the records of the whole file
 * without its region markers, then the rows and columns the options select. Rows count from the file's first record,
 * and a line or region selection keeps the body rows that start inside it.
 *
 * @internal
 */
final class TypedTableInclude
{
    private string $separator;

    /**
     * The start of each record kept once the region markers are dropped, in the file's content.
     *
     * @var list<int>
     */
    private array $starts = [];

    public function __construct(
        private TypedIncludedFile $file,
        private IncludeNodeOptions $options,
        private ?Attrs $attrs,
        private bool $positions,
    ) {
        $this->separator = $options->code === 'tsv' ? "\t" : ',';
    }

    /**
     * The table of the selected bytes `[$first, $last)` of the file's content, or the failure that refuses it.
     */
    public function build(int $first, int $last): Table|DiagnosticCode
    {
        $content = $this->file->content;
        $frame = new Frame(Frame::CODE, $this->file->bom + $first);
        $selected = substr($content, $first, $last - $first);
        $trailing = str_ends_with($selected, "\r\n") ? 2 : (str_ends_with($selected, "\n") ? 1 : 0);
        $frame->end = $this->file->bom + $last - $trailing;
        $frame->attrs = $this->attrs === null ? null : clone $this->attrs;
        $frame->delimited = $this->separator;
        $positions = $this->positions ? new TypedPositions($this->file->text, 0, $this->file->id) : null;
        $factory = new TypedTableFactory($positions, new TypedInlineFactory($this->file->text, $positions));
        $table = $factory->delimited($frame, $this->withoutMarkers($content));
        $groups = $this->selectedRows($table, $first, $last);
        if ($groups instanceof DiagnosticCode) {
            return $groups;
        }
        $table = $table->withChildren($groups);

        return $this->options->cols === null ? $table : $this->selectedColumns($table, $this->options->cols);
    }

    /**
     * The place in the file of a quote left open, which the include reports (C2-B-181).
     */
    public function unclosedQuote(): ?ByteRange
    {
        $quote = TableInclude::unclosedQuote($this->file->content, $this->separator);

        return $quote === null ? null : new ByteRange($this->file->bom + $quote, $this->file->bom + $quote + 1);
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>|\MarkupCarve\Carve\Diagnostics\DiagnosticCode
     */
    private function selectedRows(Table $table, int $first, int $last): DiagnosticCode|array
    {
        $rows = $this->options->rows;
        if ($rows !== null) {
            [$from, $to] = array_map('intval', explode('-', $rows, 2));
            if ($from > $this->rowCount($table)) {
                return DiagnosticCode::IncludeRowsOutOfRange;
            }

            return $this->bodyRows($table, static fn (int $index, int $start): bool => $index + 1 >= $from && $index + 1 <= $to);
        }
        if ($this->options->lines !== null || $this->options->region !== null) {
            return $this->bodyRows($table, static fn (int $index, int $start): bool => $start >= $first && $start < $last);
        }

        return $table->children;
    }

    /**
     * The groups with the body rows `$keep` takes by their record index; head and foot rows stay.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param \Closure(int, int): bool $keep
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function bodyRows(Table $table, Closure $keep): array
    {
        $index = 0;
        $groups = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableBody) {
                $index += $group instanceof TableHead || $group instanceof TableFoot ? count($group->children) : 0;
                $groups[] = $group;

                continue;
            }
            $kept = [];
            foreach ($group->children as $row) {
                if ($keep($index, $this->starts[$index] ?? -1)) {
                    $kept[] = $row;
                }
                $index++;
            }
            $groups[] = $group->withChildren($kept);
        }

        return $groups;
    }

    private function rowCount(Table $table): int
    {
        $count = 0;
        foreach ($table->children as $group) {
            if ($group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot) {
                $count += count($group->children);
            }
        }

        return $count;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param array<string>|string $spec A range of column numbers, or the names in the first header row.
     */
    private function selectedColumns(Table $table, array|string $spec): Table|DiagnosticCode
    {
        $indexes = is_string($spec) ? $this->rangeColumns($spec, count($table->columns)) : $this->namedColumns($table, $spec);
        if ($indexes instanceof DiagnosticCode) {
            return $indexes;
        }
        $groups = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                $groups[] = $group;

                continue;
            }
            $rows = [];
            foreach ($group->children as $row) {
                $rows[] = $row instanceof TableRow ? $this->rowColumns($row, $indexes) : $row;
            }
            $groups[] = $group->withChildren($rows);
        }

        return $table->withChildren($groups)->withColumns(array_map(static fn (int $at) => $table->columns[$at], $indexes));
    }

    /**
     * A short record stays short: the columns it lacks behind its last selected cell add no cell, as a delimited table
     * pads no row; one it lacks before that cell keeps its place with an empty cell.
     *
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param list<int> $indexes
     */
    private function rowColumns(TableRow $row, array $indexes): TableRow
    {
        $cells = $row->children;
        $kept = [];
        $filled = 0;
        foreach ($indexes as $at) {
            $kept[] = $cells[$at] ?? new TableCell([new CellParagraph([])], false);
            $filled = isset($cells[$at]) ? count($kept) : $filled;
        }

        return $row->withChildren(array_slice($kept, 0, $filled));
    }

    /**
     * @return list<int>|\MarkupCarve\Carve\Diagnostics\DiagnosticCode
     */
    private function rangeColumns(string $spec, int $width): DiagnosticCode|array
    {
        if (TableBuilder::count($this->attrs, 'header-rows') !== 0) {
            return DiagnosticCode::IncludeColsInvalid;
        }
        [$from, $to] = array_map('intval', explode('-', $spec, 2));

        return $to > $width ? DiagnosticCode::IncludeColsInvalid : range($from - 1, $to - 1);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param array<string> $requested
     *
     * @return list<int>|\MarkupCarve\Carve\Diagnostics\DiagnosticCode
     */
    private function namedColumns(Table $table, array $requested): DiagnosticCode|array
    {
        $head = $table->children[0] ?? null;
        $first = $head instanceof TableHead ? ($head->children[0] ?? null) : null;
        if (!$first instanceof TableRow) {
            return DiagnosticCode::IncludeColsInvalid;
        }
        $names = [];
        foreach ($first->children as $at => $cell) {
            $names[$cell instanceof TableCell ? $this->cellText($cell) : ''][] = $at;
        }
        $indexes = [];
        foreach ($requested as $name) {
            if (count($names[$name] ?? []) !== 1) {
                return DiagnosticCode::IncludeColsInvalid;
            }
            $indexes[] = $names[$name][0];
        }

        return count(array_unique($indexes)) === count($indexes) ? $indexes : DiagnosticCode::IncludeColsDuplicate;
    }

    private function cellText(TableCell $cell): string
    {
        $text = '';
        foreach ($cell->children as $paragraph) {
            foreach ($paragraph instanceof CellParagraph ? $paragraph->children : [] as $node) {
                $text .= $node instanceof Text ? $node->value : '';
            }
        }

        return $text;
    }

    /**
     * The file without its region marker records; the start of each record kept goes to `$starts`.
     */
    private function withoutMarkers(string $content): string
    {
        $text = '';
        $length = strlen($content);
        $starts = $this->recordStarts($content);
        foreach ($starts as $at => $start) {
            $record = substr($content, $start, ($starts[$at + 1] ?? $length) - $start);
            $marker = substr_count($record, "\n") <= 1 ? Selection::marker($record, true) : null;
            if (is_array($marker) && ($marker[0] || $marker[1] !== '')) {
                continue;
            }
            $text .= $record;
            $this->starts[] = $start;
        }

        return $text;
    }

    /**
     * @return list<int>
     */
    private function recordStarts(string $content): array
    {
        $starts = [];
        $quoted = false;
        $fieldStart = true;
        $recordStart = 0;
        for ($at = 0, $length = strlen($content); $at < $length; $at++) {
            $char = $content[$at];
            if ($char === '"') {
                if ($quoted && $at + 1 < $length && $content[$at + 1] === '"') {
                    $at++;
                } elseif ($quoted || $fieldStart) {
                    $quoted = !$quoted;
                }
            } elseif (!$quoted && $char === "\n") {
                $starts[] = $recordStart;
                $recordStart = $at + 1;
                $fieldStart = true;
            } else {
                $fieldStart = !$quoted && $char === $this->separator;
            }
        }
        if ($recordStart < $length) {
            $starts[] = $recordStart;
        }

        return $starts;
    }
}
