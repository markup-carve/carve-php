<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * C2-W-088, C2-W-117: a loss in a table, or around it, makes each candidate of the escape rounds fail, so a missing escape
 * in another cell stays unseen. The rows that do not read back as their `CellForms` are written again from these forms, in
 * a table of their own. A cell or a row that has no spelling stands there as what its own source reads as.
 *
 * @internal
 */
final class TableRepair
{
    private readonly CellPrints $prints;

    /**
     * The definitions of the tree, which the cells may refer to.
     */
    private CellDefinitions $definitions;

    /**
     * The source that was read last, its tree and its tables.
     *
     * @var array{string, \MarkupCarve\Carve\Ast\Node\Document, array<int, \MarkupCarve\Carve\Writer\FormTable>}|null
     */
    private ?array $last = null;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \Closure(
     *     \MarkupCarve\Carve\Ast\Node\Document,
     *     \MarkupCarve\Carve\Layout\Layout,
     * ): \MarkupCarve\Carve\Writer\WriteResult $write
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $parse Reads a source with positions.
     * @param bool $aligned Whether the cells are padded to the width of their column (C2-W-118).
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Layout\Layout): string $bare The form that
     *   the write of a tree starts from, before its escape rounds.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly Closure $write,
        private readonly Closure $parse,
        private readonly bool $aligned,
        private readonly Closure $bare,
    ) {
        $this->prints = new CellPrints();
        $this->definitions = new CellDefinitions($read, []);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written The write of `$tree`.
     * @param bool $onlyBlocks Whether the write lost only the blocks of cells, so each row reads back as it was written.
     */
    public function with(Document $tree, WriteResult $written, bool $onlyBlocks = false): WriteResult
    {
        if ($written->diagnostics === []) {
            return $written;
        }
        // Without one of these a row that reads back has no other form (`withEveryEscape()`).
        if ($onlyBlocks && !$this->aligned && strpbrk($written->source, '\\_') === false) {
            return $written;
        }
        $list = new TableList($this->read, $tree, $written->diagnostics);
        if ($list->tables === []) {
            return $written;
        }
        $read = $this->tables($written->source);
        if (count($read) !== count($list->tables)) {
            return $written;
        }
        if ($onlyBlocks && !$this->aligned) {
            return new WriteResult($this->withEveryEscape($written, null), $written->diagnostics);
        }
        $frames = new TableFrames($this->read, $this->prints, array_values($list->tables), array_keys($list->tables));
        $split = new SplitTables($this->read, $frames, $written->diagnostics);
        $unsplit = new WriteResult($written->source, $split->unsplit(array_values($list->tables), $read));

        $settled = $split->settled($tree, $this->rowsRepaired($tree, $unsplit, $list, $frames, $read));

        return new WriteResult($this->withEveryEscape($settled, $list), $settled->diagnostics);
    }

    /**
     * C2-W-003, C2-W-166: a loss makes the escape rounds of its table fail, which leaves the escapes of the openers that a
     * parse reported alone. The rows of the source itself lose nothing, so their write has the escapes a second format gives.
     * A row that took in a cell, and one below a row span (CC-9362), keep their form.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Writer\TableList|null $list The tables of the tree, null where each row reads back.
     */
    private function withEveryEscape(WriteResult $written, ?TableList $list): string
    {
        $source = $written->source;
        // A text takes a backslash before `_` where no parse reports one.
        if (strpbrk($source, '\\_') === false) {
            return $source;
        }
        $read = $this->tables($source);
        $rows = [];
        $differing = $list === null ? []
            : $this->differing((new FlatTables($this->read, $list->tables, $written->diagnostics))->tables, $read);
        foreach ($read as $at => $table) {
            $kept = array_diff_key($table->rows, array_flip($differing[$at] ?? []));
            $rows[$at] = array_filter($kept, static fn (FormRow $row): bool => !$row->marksRowSpan());
        }
        $places = new RowPlaces($source);
        $rows = $this->aligned ? array_filter($rows) : $this->withoutSettled($rows, $read, $places, $source);
        if ($rows === []) {
            return $source;
        }
        $escaped = [];
        foreach ($this->written($read, $rows, []) as $at => $table) {
            $lines = $places->of($read[$at]);
            foreach ($table as $index => $row) {
                $before = isset($lines[$index]) ? $places->lines($lines[$index]) : [];
                if (($this->aligned || $row->lines !== $before) && $this->unescaped($row->lines) === $this->unescaped($before)) {
                    $escaped[$at][$index] = $row;
                }
            }
            // The padding is that of every row.
            if ($this->aligned && count($escaped[$at] ?? []) !== count($read[$at]->rows)) {
                unset($escaped[$at]);
            }
        }

        return $escaped === [] ? $source : $this->placed($source, $read, $read, [], $escaped)[0];
    }

    /**
     * `$rows` without those that a write of their own would leave as they are (`SettledRows`).
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $rows By table and index.
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of `$source`.
     * @param \MarkupCarve\Carve\Writer\RowPlaces $places
     * @param string $source
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    private function withoutSettled(array $rows, array $read, RowPlaces $places, string $source): array
    {
        $rows = array_filter($rows);
        if ($rows === []) {
            return [];
        }
        $tree = $this->last[1] ?? ($this->parse)($source);
        $settled = new SettledRows($this->read, $source, $tree, $places, array_intersect_key($read, $rows));
        $open = $settled->open($rows);
        $nodes = [];
        $indexes = [];
        foreach ($open as $at => $kept) {
            [$table, $indexes[$at]] = $read[$at]->only($this->read, array_keys($kept));
            $nodes[] = $table->node($this->read, $this->prints);
        }

        $open = $open === [] ? [] : $settled->beside($open, $indexes, ($this->bare)(...$this->document($nodes)));
        // A header row that opens its table takes other marks than one behind the rows of the source.
        foreach ($open as $at => $kept) {
            ksort($kept);
            $place = 0;
            foreach ($kept as $index => $row) {
                if ($index !== $place++ && $row->isHeader()) {
                    $open[$at] = $rows[$at];

                    break;
                }
            }
        }

        return $open;
    }

    /**
     * The lines of a row without backslashes, and in an aligned table without padding.
     *
     * @param array<string> $lines
     *
     * @return array<string>
     */
    private function unescaped(array $lines): array
    {
        $lines = str_replace('\\', '', $lines);

        return $this->aligned ? (array)preg_replace('/ +\|/', ' |', $lines) : $lines;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Writer\TableList $list The tables of `$tree`.
     * @param \MarkupCarve\Carve\Writer\TableFrames $frames
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     */
    private function rowsRepaired(Document $tree, WriteResult $written, TableList $list, TableFrames $frames, array $read): WriteResult
    {
        $flat = new FlatTables($this->read, $list->tables, $written->diagnostics);
        // The padding follows the shortest spelling of the rows, so an aligned table with a lost field is written again too.
        $strict = $this->aligned ? new FlatTables($this->read, $list->tables, []) : $flat;
        $failed = $this->differing($strict->tables, $read);
        $refused = $this->isRefused($written->diagnostics);
        $missing = new MissingContent($this->read, $this->prints);
        $losses = new TableLosses($this->prints, $flat, $frames, $missing, $refused);
        $values = new CellValues($this->read, $tree);
        $differing = $failed;
        $failed = $this->aligned ? $losses->withLossyRows($failed) : $failed;
        if ($failed === [] && !$refused) {
            $kept = $losses->withoutHeldColumns($written->diagnostics, $read);

            return new WriteResult($written->source, $losses->completed($tree, $values, $kept, $read));
        }
        // The rows of a table that reads back with more or fewer of them have no place of their own.
        $whole = array_filter(
            $failed,
            static fn (int $at): bool => count($flat->tables[$at]->rows) === count($read[$at]->rows),
            ARRAY_FILTER_USE_KEY,
        );
        $this->definitions = new CellDefinitions($this->read, $list->definitions);
        $repaired = $this->better(
            $this->repaired(array_intersect_key($flat->tables, $whole), $read, $whole, $missing),
            $flat->tables,
            $read,
            $missing,
        );
        [$source, $repaired, $now] = $this->placed($written->source, $flat->tables, $read, $whole, $repaired);

        $differing = array_intersect_key($differing, $whole);

        return new WriteResult($source, $losses->with($tree, $values, $written->diagnostics, $differing, $repaired, $now));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    private function isRefused(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry->code->value === 'writer-refused') {
                return true;
            }
        }

        return false;
    }

    /**
     * `$source` with the new rows, without those of a table that then does not hold them.
     *
     * @param string $source
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     * @param array<int, array<int>> $failed
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired
     *
     * @return array{string, array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>, array<int, \MarkupCarve\Carve\Writer\FormTable>}
     *   The source, its new rows and its tables.
     */
    private function placed(string $source, array $tables, array $read, array $failed, array $repaired): array
    {
        $rows = new RowSources($source);
        for ($round = 0; $repaired !== [] && $round < 2; $round++) {
            [$with, $repaired] = $rows->with($read, $repaired);
            $now = $this->tables($with);
            $broken = $this->broken($tables, $failed, $repaired, $now);
            if ($broken === []) {
                return [$with, $repaired, $now];
            }
            $repaired = array_diff_key($repaired, $broken);
        }

        return [$source, [], $read];
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Writer\FormTable>
     */
    private function tables(string $source): array
    {
        if ($this->last !== null && $this->last[0] === $source) {
            return $this->last[2];
        }
        $tables = [];
        $forms = new CellForms($this->read);
        $document = ($this->parse)($source);
        foreach ((new TableList($this->read, $document))->tables as $path => $table) {
            $tables[] = $forms->table($table, $path);
        }
        $this->last = [$source, $document, $tables];

        return $tables;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     *
     * @return array<int, array<int>> The indexes of the rows that differ, by table.
     */
    private function differing(array $tables, array $read): array
    {
        $rows = [];
        foreach ($tables as $at => $table) {
            $rows[$at] = isset($read[$at]) ? $table->differing($read[$at], $this->prints) : array_keys($table->rows);
        }

        return array_filter($rows);
    }

    /**
     * The new rows by table and index, without those that still do not read back.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the first write.
     * @param array<int, array<int>> $failed
     * @param \MarkupCarve\Carve\Writer\MissingContent $missing
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>
     */
    private function repaired(array $tables, array $read, array $failed, MissingContent $missing): array
    {
        $joined = new JoinedRows(
            $this->read,
            $this->prints,
            $this->alone(...),
            $this->tables(...),
        );
        $forms = $this->formed($tables, $failed, $joined->forms(...));
        $spelled = $forms;
        $rows = [];
        if (!$this->aligned) {
            $forms = $this->changed($forms, $read);
            $rows = $this->lined($forms, $tables);
            foreach ($rows as $at => $lined) {
                $forms[$at] = array_diff_key($forms[$at], $lined);
            }
        }
        $forms = array_filter($forms);
        $escapable = $forms;
        foreach ($this->aligned ? [] : $this->escaped($tables, $forms, $joined) as $at => $lost) {
            $escapable[$at] = array_diff_key($forms[$at], $lost);
            // Where all the escapes give back no more than the first write, a write of the row alone does not either.
            $forms[$at] = array_diff_key($forms[$at], array_diff_key($lost, $this->gaining($lost, $tables[$at], $read[$at], $missing)));
        }
        $rows = $this->withRows($rows, $this->written($tables, array_filter($escapable), $spelled));
        $open = [];
        foreach ($forms as $at => $table) {
            $open[$at] = array_keys(array_diff_key($table, $rows[$at] ?? []));
        }
        $open = array_filter($open);
        if ($open === []) {
            return $rows;
        }
        $forms = $this->formed($tables, $open, $this->readRows(...));
        foreach ($this->aligned ? [] : $forms as $at => $table) {
            $forms[$at] = $this->gaining($table, $tables[$at], $read[$at], $missing);
        }
        $forms = array_filter($forms);
        foreach ($forms as $at => $table) {
            $spelled[$at] = array_replace($spelled[$at] ?? [], $table);
        }

        return $this->withRows($rows, $this->written($tables, $forms, $spelled));
    }

    /**
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $rows
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $more
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>
     */
    private function withRows(array $rows, array $more): array
    {
        foreach ($more as $at => $found) {
            $rows[$at] = ($rows[$at] ?? []) + $found;
        }

        return $rows;
    }

    /**
     * Those of `$forms` that give back more of their rows of `$table` than the first write.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $forms
     * @param \MarkupCarve\Carve\Writer\FormTable $table
     * @param \MarkupCarve\Carve\Writer\FormTable $read The table of the first write.
     * @param \MarkupCarve\Carve\Writer\MissingContent $missing
     *
     * @return array<int, \MarkupCarve\Carve\Writer\FormRow>
     */
    private function gaining(array $forms, FormTable $table, FormTable $read, MissingContent $missing): array
    {
        foreach ($forms as $index => $form) {
            if (!$this->isBetter($table->rows[$index], $form, $read->rows[$index], $missing)) {
                unset($forms[$index]);
            }
        }

        return $forms;
    }

    /**
     * The rows of `$forms` that no escape gives back, as they read with every escape.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $forms
     * @param \MarkupCarve\Carve\Writer\JoinedRows $joined
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    private function escaped(array $tables, array $forms, JoinedRows $joined): array
    {
        $spelled = [];
        foreach ($forms as $at => $rows) {
            $spelled[$at] = $tables[$at]->withRows($rows);
        }

        return $this->formed($spelled, array_map(array_keys(...), $forms), $joined->lost(...));
    }

    /**
     * `$forms` without the rows of which the first write already gives back all that they can hold.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $forms
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the first write.
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    private function changed(array $forms, array $read): array
    {
        foreach ($forms as $at => $table) {
            foreach ($table as $index => $form) {
                if ($this->isGivenBack($form, $read[$at]->rows[$index])) {
                    unset($forms[$at][$index]);
                }
            }
        }

        return $forms;
    }

    /**
     * Whether `$read` is `$form`, or has a mark that joins nothing as its text. A text that reads as a mark needs an escape.
     */
    private function isGivenBack(FormRow $form, FormRow $read): bool
    {
        foreach (array_keys($form->cells) as $cell) {
            if ($read->lacksMark($cell, $form)) {
                return false;
            }
        }

        return $form->spells($read, $this->prints);
    }

    /**
     * The rows of `$forms` whose source line is known.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $forms
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>
     */
    private function lined(array $forms, array $tables): array
    {
        $rows = [];
        foreach ($forms as $at => $table) {
            foreach ($table as $index => $form) {
                if ($form->line !== null && $tables[$at]->rows[$index]->isBare($this->read)) {
                    $rows[$at][$index] = new RepairedRow($form, [$form->line]);
                }
            }
        }

        return $rows;
    }

    /**
     * The rows `$open` in the forms that `$change` gives them.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, array<int>> $open
     * @param \Closure(array<int, \MarkupCarve\Carve\Writer\FormRow>): array<int, \MarkupCarve\Carve\Writer\FormRow> $change
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    private function formed(array $tables, array $open, Closure $change): array
    {
        $rows = [];
        $places = [];
        foreach ($open as $at => $indexes) {
            foreach ($indexes as $index) {
                $rows[] = $tables[$at]->rows[$index];
                $places[] = [$at, $index];
            }
        }
        $forms = [];
        foreach ($change($rows) as $place => $form) {
            [$at, $index] = $places[$place];
            $forms[$at][$index] = $form;
        }

        return $forms;
    }

    /**
     * The rows `$forms` that read back from a table of their own.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $forms
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $spelled What every failed row can hold.
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>
     */
    private function written(array $tables, array $forms, array $spelled): array
    {
        if ($forms === []) {
            return [];
        }
        $parts = [];
        foreach ($forms as $at => $rows) {
            ksort($rows);
            // A row with a loss makes the escape rounds of the table fail.
            $table = $tables[$at]->withRows($rows + ($spelled[$at] ?? []));
            if ($this->aligned) {
                // The padding is that of every row.
                $parts[] = [$at, array_keys($table->rows), $table];
            } else {
                [$only, $indexes] = $table->only($this->read, array_keys($rows));
                $parts[] = [$at, $indexes, $only];
            }
        }
        $nodes = [];
        foreach ($parts as [, , $table]) {
            $nodes[] = $table->node($this->read, $this->prints);
        }
        [$source, $read] = $this->alone($nodes);
        $places = new RowPlaces($source);
        $found = [];
        foreach ($parts as $place => [$at, $indexes, $table]) {
            $back = $read[$place] ?? null;
            if ($back === null) {
                continue;
            }
            $differing = array_flip($table->differing($back, $this->prints));
            $lines = $places->of($back);
            foreach ($indexes as $row => $index) {
                if ($index === null) {
                    continue;
                }
                $isWanted = isset($forms[$at][$index]) || ($this->aligned && $differing === []);
                if ($isWanted && isset($lines[$row]) && !isset($differing[$row])) {
                    $found[$at][$index] = new RepairedRow($table->rows[$row], $places->lines($lines[$row]));
                }
            }
        }

        return $found;
    }

    /**
     * The new rows that give back more than the first write does.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     * @param \MarkupCarve\Carve\Writer\MissingContent $missing
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>
     */
    private function better(array $repaired, array $tables, array $read, MissingContent $missing): array
    {
        foreach ($repaired as $at => $rows) {
            foreach ($rows as $index => $row) {
                if (!$this->isBetter($tables[$at]->rows[$index], $row->form, $read[$at]->rows[$index] ?? null, $missing)) {
                    unset($repaired[$at][$index]);
                }
            }
        }

        return array_filter($repaired);
    }

    private function isBetter(FormRow $wanted, FormRow $form, ?FormRow $before, MissingContent $missing): bool
    {
        if ($before === null || $wanted->equals($form, $this->prints)) {
            return true;
        }
        // An aligned row that loses as much as before still has the new padding.
        $limit = $this->aligned ? 1 : 0;

        return $this->lost($wanted, $form, $missing) - $this->lost($wanted, $before, $missing) < $limit;
    }

    private function lost(FormRow $wanted, FormRow $read, MissingContent $missing): int
    {
        $lost = 0;
        foreach ($wanted->cells as $at => $items) {
            $lost += count($missing->of($items, $read->cells[$at] ?? [])) + (int)$wanted->lacksMark($at, $read);
        }

        return $lost;
    }

    /**
     * `$rows`, each as its own source reads, written in a table of its own, since a loss in one hides the escapes
     * of the others. Cells that a row takes in are left empty.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     *
     * @return array<int, \MarkupCarve\Carve\Writer\FormRow>
     */
    private function readRows(array $rows): array
    {
        $tables = [];
        $last = [];
        foreach ($rows as $row) {
            $columns = array_fill(0, max(1, count($row->cells)), new TableColumn());
            $alone = $row->alone($this->read);
            $nodes = $alone->marksRowSpan() ? [$alone->above()->row, $alone->node($this->read, $this->prints)]
                : [$alone->node($this->read, $this->prints)];
            $tables[] = new Table([new TableBody($nodes)], $columns);
            $last[] = count($nodes) - 1;
        }
        [, $read] = $this->alone($tables);
        foreach (array_keys($rows) as $place => $at) {
            $back = ($read[$place] ?? null)?->rows[$last[$place]] ?? null;
            if ($back !== null && $back->cells !== [] && count($back->cells) <= count($rows[$at]->cells)) {
                $rows[$at] = $rows[$at]->withCells(array_pad($back->cells, count($rows[$at]->cells), []));
            }
        }

        return $rows;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node\Table> $tables
     *
     * @return array{string, array<int, \MarkupCarve\Carve\Writer\FormTable>} The source of the pipe tables on their own,
     *   and the tables it reads as.
     */
    private function alone(array $tables): array
    {
        $source = ($this->write)(...$this->document($tables))->source;

        return [$source, $this->tables($source)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node\Table> $tables
     *
     * @return array{\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Layout\Layout} The pipe tables on their own, with
     *   the definitions that they can meet.
     */
    private function document(array $tables): array
    {
        $layout = new Layout(array_map(
            static fn (int $at): LayoutNode => new LayoutNode('/children/' . $at, sourceFormat: SourceFormat::Pipe),
            array_keys(array_values($tables)),
        ));

        return [$this->read->document(array_values([...$tables, ...$this->definitions->for($tables)])), $layout];
    }

    /**
     * The tables of which `$read` does not hold a new row, or a row that read back before.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables
     * @param array<int, array<int>> $failed
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     *
     * @return array<int, bool>
     */
    private function broken(array $tables, array $failed, array $repaired, array $read): array
    {
        if (count($read) !== count($tables)) {
            return array_fill_keys(array_keys($repaired), true);
        }
        $broken = [];
        foreach ($repaired as $at => $table) {
            $rows = array_map(static fn (RepairedRow $row): FormRow => $row->form, $table);
            $open = array_diff($failed[$at] ?? [], array_keys($rows));
            $wanted = $tables[$at]->withRows($rows);
            foreach (array_diff($wanted->differing($read[$at], $this->prints), $open) as $index) {
                if (!isset($read[$at]->rows[$index]) || !$wanted->rows[$index]->spells($read[$at]->rows[$index], $this->prints)) {
                    $broken[$at] = true;
                }
            }
        }

        return $broken;
    }
}
