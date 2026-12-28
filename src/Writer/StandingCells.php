<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-124: a loss is reported at the node that did not read back. The write compares the cells of a row by their place, so
 * behind cells that its source joined, it also reports cells that stand there.
 *
 * @internal
 */
final class StandingCells
{
    /**
     * The report of a span. A `^` that stands can join another cell than its own, so its place does not refute the report.
     *
     * @var string
     */
    private const SPAN_FIELD = '~/(?:colspan|rowspan|span)$~D';

    private readonly CellPrints $prints;

    private readonly JoinedPlaces $places;

    private readonly LossEntry $entries;

    /**
     * @var array<string, true> The paths of the reports to leave out.
     */
    private array $dropped = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $added = [];

    public function __construct(private readonly RowPairs $rows)
    {
        $this->prints = new CellPrints();
        $this->places = new JoinedPlaces();
        $this->entries = new LossEntry();
    }

    /**
     * `$written` without the reports of cells that stand in it. If such a report named a whole cell, a cell that was taken
     * in gets it.
     */
    public function settled(WriteResult $written): WriteResult
    {
        $this->dropped = [];
        $this->added = [];
        foreach ($this->reportsByRow($written->diagnostics) as $index => $reports) {
            $layout = $this->rows->layouts->of($this->rows->held[$index]);
            $places = $layout === null ? null
                : $this->places->of($layout, $this->rows->held[$index], $this->rows->after[$index]);
            if ($layout !== null && $places !== null) {
                $this->correct($index, $layout, $places, $reports);
            }
        }
        if ($this->dropped === []) {
            return $written;
        }
        $kept = array_filter(
            $written->diagnostics,
            fn (Diagnostic $entry): bool => !isset($this->dropped[(string)$entry->path]),
        );

        return new WriteResult($written->source, EntryOrder::sort($this->rows->tree, [...array_values($kept), ...$this->added]));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $reports
     *
     * @return array<int, \MarkupCarve\Carve\Writer\CellReports> By the index of the row.
     */
    private function reportsByRow(array $reports): array
    {
        $indexes = [];
        foreach ($this->rows->after === [] ? [] : $this->rows->held as $index => $row) {
            $indexes[$row->path] = $index;
        }
        $found = [];
        foreach ($indexes === [] ? [] : $reports as $entry) {
            $path = (string)$entry->path;
            $row = $path;
            while ($row !== '' && !isset($indexes[$row])) {
                $row = substr($row, 0, (int)strrpos($row, '/'));
            }
            $steps = explode('/', substr($path, strlen($row)), 5);
            if ($row !== '' && ($steps[1] ?? '') === 'children' && isset($steps[2])) {
                $found[$indexes[$row]] ??= new CellReports();
                $found[$indexes[$row]]->add((int)$steps[2], $steps[3] ?? null, $entry);
            }
        }

        return $found;
    }

    /**
     * @param int $index
     * @param \MarkupCarve\Carve\Writer\RowLayout $layout
     * @param array<int, int|null> $places The place in the source of each cell of the row, null for one taken in.
     * @param \MarkupCarve\Carve\Writer\CellReports $reports
     */
    private function correct(int $index, RowLayout $layout, array $places, CellReports $reports): void
    {
        $row = $this->rows->held[$index];
        $same = [];
        $content = [];
        foreach (array_keys($reports->whole + $reports->inside + $reports->fields) as $at) {
            $cell = $row->cells[$at] ?? null;
            $back = $this->rows->after[$index]->cells[$places[$at] ?? -1] ?? null;
            // A `^` that stands can join another cell than its own.
            if ($cell === null || $back === null || $cell->span === TableCellSpan::Rowspan) {
                continue;
            }
            if ($this->isSameCell($cell, $back)) {
                $same[$at] = true;
            }
            if (isset($reports->inside[$at]) && $this->holdsContent($cell, $back) && !$this->isGrown($layout, $at, $back)) {
                $content[$at] = true;
            }
        }
        $moved = array_merge(...array_intersect_key($reports->whole, $same));
        $standing = [...$moved, ...array_merge(...array_intersect_key($reports->inside, $content))];
        foreach (array_intersect_key($reports->fields, $same) as $at => $entries) {
            foreach ($entries as $entry) {
                if ($row->cells[$at]->span === TableCellSpan::Colspan || !$this->isOfSpan($entry)) {
                    $standing[] = $entry;
                }
            }
        }
        if ($standing !== []) {
            $this->drop($standing);
            $this->nameTaken($row, $layout, $places, $reports, count($moved));
        }
    }

    /**
     * Reports the cells that another one took in and that have no report in their place: the first `$moved` of them, and
     * those without a report of their content. The report of a cell counts for its fields and for the span of the marks behind it.
     *
     * @param \MarkupCarve\Carve\Writer\HeldRow $row
     * @param \MarkupCarve\Carve\Writer\RowLayout $layout
     * @param array<int, int|null> $places
     * @param \MarkupCarve\Carve\Writer\CellReports $reports
     * @param int $moved
     */
    private function nameTaken(HeldRow $row, RowLayout $layout, array $places, CellReports $reports, int $moved): void
    {
        $unnamed = array_filter(
            array_keys($places, null, true),
            static fn (int $at): bool => $row->cells[$at]->span === null && !isset($reports->whole[$at]),
        );
        foreach (array_values($unnamed) as $order => $at) {
            if ($order >= $moved && isset($reports->inside[$at])) {
                continue;
            }
            $this->added[] = $this->entries->node($row->cells[$at], "$row->path/children/$at");
            $this->drop($reports->fields[$at] ?? []);
            foreach (array_filter($layout->columnSpans[$at] ?? [], is_int(...)) as $mark) {
                $this->drop(array_filter($reports->fields[$mark] ?? [], $this->isOfSpan(...)));
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    private function drop(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->dropped[(string)$entry->path] = true;
        }
    }

    private function isOfSpan(Diagnostic $entry): bool
    {
        return preg_match(self::SPAN_FIELD, (string)$entry->path) === 1;
    }

    /**
     * Whether `$back` is `$cell` with all of its fields. The report of a whole cell counts for its spans too.
     */
    private function isSameCell(TableCell $cell, TableCell $back): bool
    {
        return $cell->colspan === $back->colspan && $cell->rowspan === $back->rowspan
            && $this->prints->of($cell) === $this->prints->of($back);
    }

    /**
     * Whether `$back` holds what `$cell` does. A join can cut the spans of a cell short and take in its attributes.
     */
    private function holdsContent(TableCell $cell, TableCell $back): bool
    {
        if ($cell->span !== $back->span || count($cell->children) !== count($back->children)) {
            return false;
        }
        foreach ($cell->children as $at => $child) {
            if ($this->prints->of($child) !== $this->prints->of($back->children[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$back` spans more than its cell in the tree. A lost span has a report of its own, one that the cell gained
     * from a `^` in another column has none.
     */
    private function isGrown(RowLayout $layout, int $at, TableCell $back): bool
    {
        return ($back->rowspan ?? 1) > count($layout->spans[$at] ?? []) + 1
            || ($back->colspan ?? 1) > count($layout->columnSpans[$at] ?? []) + 1;
    }
}
