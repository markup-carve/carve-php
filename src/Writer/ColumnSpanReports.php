<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117: the reports of the column spans of a write whose escapes changed after its tables were compared. An escape can
 * give a row back the marks that it had lost, and join other cells of the same row.
 *
 * @internal
 */
final class ColumnSpanReports
{
    /**
     * The place of the report of a column span: its row and its cell.
     *
     * @var string
     */
    private const SPAN_PLACE = '~^(.+)/children/(\d+)/(?:colspan|span)$~D';

    private readonly ColumnMarks $marks;

    /**
     * The lost marks of the rows compared so far, by the index of the row: each can have a report, so a row is compared once.
     *
     * @var array<int, array<\MarkupCarve\Carve\Writer\LostColumnMark>>
     */
    private array $lost = [];

    public function __construct(private readonly RowPairs $rows)
    {
        $this->marks = new ColumnMarks();
    }

    /**
     * `$written` with a report of each column span that it lost, and with none of one that stands.
     */
    public function settled(WriteResult $written): WriteResult
    {
        $kept = $this->withoutStanding($written->diagnostics);
        $known = [];
        foreach ($kept as $entry) {
            $known[(string)$entry->path] = true;
        }
        $added = array_diff_key($this->unnamed($known), $known);

        return $added === [] && count($kept) === count($written->diagnostics) ? $written
            : new WriteResult($written->source, EntryOrder::sort($this->rows->tree, [...$kept, ...array_values($added)]));
    }

    /**
     * `$reports` without those of column spans that stand in the source.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $reports
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function withoutStanding(array $reports): array
    {
        $indexes = [];
        foreach ($this->rows->after === [] ? [] : $this->rows->held as $at => $row) {
            $indexes[$row->path] = $at;
        }
        $standing = [];

        return array_values(array_filter($reports, function (Diagnostic $entry) use ($indexes, &$standing): bool {
            $index = preg_match(self::SPAN_PLACE, (string)$entry->path, $match) === 1 ? $indexes[$match[1]] ?? null : null;
            if ($index === null) {
                return true;
            }
            $standing[$index] ??= $this->standingIn($index);

            return !isset($standing[$index][(int)$match[2]]);
        }));
    }

    /**
     * The reports of the column spans that the source lost and that no path of `$known` names.
     *
     * @param array<string, true> $known
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> By path.
     */
    private function unnamed(array $known): array
    {
        $entries = new LossEntry();
        $found = [];
        foreach (array_keys($this->rows->after) as $index) {
            $row = $this->rows->held[$index];
            $lost = $this->lostIn($index);
            if ($lost === [] || $this->isIn($row->path, $known)) {
                continue;
            }
            foreach ($lost as $mark) {
                $path = "$row->path/children/{$mark->place()}";
                if (!isset($known["$row->path/children/$mark->cell"]) && !isset($known[$path])) {
                    $entry = $entries->field($row->cells[$mark->place()], $path, $mark->field());
                    $found[(string)$entry->path] = $entry;
                }
            }
        }

        return $found;
    }

    /**
     * The supplied cells of the row `$index` whose column span stands: each mark, and each cell with all of its marks. A cell
     * whose own count is another one than its marks give reads back with that one, so its report stays.
     *
     * @return array<int, true>
     */
    private function standingIn(int $index): array
    {
        $standing = [];
        foreach ($this->rows->layouts->of($this->rows->held[$index])->columnSpans ?? [] as $at => $marks) {
            if (($this->rows->held[$index]->cells[$at]->colspan ?? 1) === count($marks) + 1) {
                $standing[$at] = true;
            }
            foreach (array_filter($marks, is_int(...)) as $mark) {
                $standing[$mark] = true;
            }
        }
        foreach ($this->lostIn($index) as $mark) {
            unset($standing[$mark->cell], $standing[$mark->place()]);
        }

        return $standing;
    }

    /**
     * @return array<\MarkupCarve\Carve\Writer\LostColumnMark>
     */
    private function lostIn(int $index): array
    {
        $layout = $this->rows->layouts->of($this->rows->held[$index]);

        return $this->lost[$index] ??= $layout === null ? []
            : $this->marks->lost($layout, $this->rows->held[$index]->row, $this->rows->after[$index]->row);
    }

    /**
     * Whether the node at `$path` or one around it is in `$known`.
     *
     * @param string $path
     * @param array<string, true> $known
     */
    private function isIn(string $path, array $known): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($known[$at])) {
                return true;
            }
        }

        return false;
    }
}
