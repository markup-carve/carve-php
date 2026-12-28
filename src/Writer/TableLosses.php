<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117, C2-W-124: the reports of a write whose table rows `TableRepair` wrote again. A cell that reads back as its
 * forms has the losses of these forms alone, and what no other cell gives back is named at its own place.
 *
 * @internal
 */
final class TableLosses
{
    /**
     * The fields whose loss a change of the source can settle.
     *
     * @var string
     */
    private const CONTENT = '~/(?:children|fallback|columns|value)(?:/\d+)?$~D';

    /**
     * @var string
     */
    private const LEFT_OUT = '~/(?:alt|dir)$~D';

    /**
     * The table and index of each row by its path in the supplied tree.
     *
     * @var array<string, array{int, int}>
     */
    private array $rows = [];

    /**
     * The paths of the reports of the first write.
     *
     * @var array<string, true>
     */
    private array $named = [];

    /**
     * What the source does not hold, by table, row and cell.
     *
     * @var array<int, array<int, array<int, array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>>>>
     */
    private array $lost = [];

    public function __construct(
        private readonly CellPrints $prints,
        private readonly FlatTables $flat,
        private readonly TableFrames $frames,
        private readonly MissingContent $missing,
        private readonly bool $refused,
        private readonly LossEntry $entries = new LossEntry(),
    ) {
        foreach ($flat->tables as $at => $table) {
            foreach ($table->rows as $index => $row) {
                $this->rows[$flat->path($row->path)] = [$at, $index];
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\CellValues $values
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports of the first write.
     * @param array<int, array<int>> $failed The rows that the first write did not give back, by table.
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired The new rows by table and index.
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function with(Node $tree, CellValues $values, array $entries, array $failed, array $repaired, array $read): array
    {
        $known = $this->flat->losses();
        $failed = array_map(array_flip(...), $failed);
        $settled = [];
        foreach (array_keys($repaired) as $at) {
            if ($this->flat->tables[$at]->differing($read[$at], $this->prints) === []) {
                $settled[$this->flat->path('/children/' . $at)] = $at;
            }
        }
        $kept = [];
        $this->named = $this->paths($entries);
        foreach ($entries as $entry) {
            if (!$this->isSettled($entry, $known, $read, $settled)) {
                $kept[] = $entry;
            }
        }
        $kept = $this->withoutHeldColumns($kept, $read);
        $named = $this->paths($kept);
        $added = [];
        // A refused write names nothing but the refusal.
        foreach ($known as $path => $entry) {
            $row = $this->rowAt($path);
            if ($row !== null && !isset($named[$path]) && ($this->refused || isset($failed[$row[0]][$row[1]]))) {
                $added[$path] = $entry;
            }
        }
        $found = $this->unnamed([...$kept, ...array_values($added)], $read, $known);

        return $this->completed($tree, $values, $kept, $read, $added, array_values($found));
    }

    /**
     * `$entries` without the lost columns that the source holds: a round that failed on another loss can name them.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function withoutHeldColumns(array $entries, array $read): array
    {
        return array_values(array_filter($entries, function (Diagnostic $entry) use ($read): bool {
            if ($entry->code->value !== 'field-unspellable' || !str_ends_with((string)$entry->path, '/columns')) {
                return true;
            }
            $at = $this->frames->indexOf(substr((string)$entry->path, 0, -strlen('/columns')));

            return $at === null || !isset($read[$at]) || !$this->frames->holdsFrame($at, $read[$at]->table);
        }));
    }

    /**
     * `$kept` with what the source lacks beside the content of the rows that differ.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\CellValues $values
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $kept
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $added What the rows that differ cannot spell, by path.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $found What else those rows lack.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function completed(
        Node $tree,
        CellValues $values,
        array $kept,
        array $read,
        array $added = [],
        array $found = [],
    ): array {
        $known = $this->flat->losses();
        $reported = [...$kept, ...$found];
        $named = $this->paths($reported);
        // The content of a node that `CellForms` unwraps is still there.
        $gone = $this->paths(array_filter(
            $reported,
            static fn (Diagnostic $entry): bool => $entry->code->value === 'structure-unspellable' && !isset($known[(string)$entry->path]),
        ));
        foreach (array_diff_key($known, $added, $named) as $path => $entry) {
            $back = $this->cellAt($path, $read);
            if ($back !== null && !$this->isIn($path, $gone) && $values->isLost($path, $back)) {
                $added[$path] = $entry;
            }
        }
        foreach (array_keys($added) as $path) {
            if (preg_match(self::LEFT_OUT, $path) === 1 && $this->isIn($path, $gone)) {
                unset($added[$path]);
            }
        }
        $all = [...$kept, ...array_values($added), ...$found];
        $lost = $this->frames->missing($read, $all);
        $spans = (new SpanLosses($this->flat, $this->prints, $all))->missing($read);

        return $this->ordered($tree, [...$all, ...$lost, ...$spans]);
    }

    /**
     * `$entries` in document order, with the direction of a node behind its other values.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function ordered(Node $tree, array $entries): array
    {
        $named = $this->paths($entries);
        $first = [];
        foreach ($entries as $at => $entry) {
            $node = preg_replace('~/(?:alt|value)$~D', '', (string)$entry->path);
            if ($node !== $entry->path && isset($named[$node . '/dir'])) {
                $first[$at] = $entry;
            }
        }

        return EntryOrder::sort($tree, [...$first, ...array_diff_key($entries, $first)]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, true>
     */
    private function paths(array $entries): array
    {
        return array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $entries), true);
    }

    /**
     * The cell of the source in the place of the supplied one that `$path` stands in.
     *
     * @param string $path
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     */
    private function cellAt(string $path, array $read): ?Node
    {
        [$table, $index, $cell] = $this->rowAt($path) ?? [0, 0, null];
        $row = $cell === null ? null : $read[$table]->rows[$index] ?? null;

        return $row?->row->children[$cell] ?? null;
    }

    /**
     * `$failed` with the rows that hold a field which `CellForms` leaves out.
     *
     * @param array<int, array<int>> $failed The indexes of rows by table.
     *
     * @return array<int, array<int>>
     */
    public function withLossyRows(array $failed): array
    {
        foreach (array_keys($this->flat->losses()) as $path) {
            $row = preg_match(self::LEFT_OUT, $path) === 1 ? $this->rowAt($path) : null;
            if ($row !== null && !in_array($row[1], $failed[$row[0]] ?? [], true)) {
                $failed[$row[0]][] = $row[1];
            }
        }
        ksort($failed);

        foreach (array_keys($failed) as $table) {
            sort($failed[$table]);
        }

        return $failed;
    }

    /**
     * Whether `$entry` names what the new source holds.
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $known
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     * @param array<string, int> $settled The paths of the tables with new rows whose every row reads back.
     */
    private function isSettled(Diagnostic $entry, array $known, array $read, array $settled): bool
    {
        $path = (string)$entry->path;
        if (
            $entry->code->value !== 'structure-unspellable'
            && ($entry->code->value !== 'field-unspellable' || preg_match(self::CONTENT, $path) !== 1)
        ) {
            return false;
        }
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($known[$at])) {
                return false;
            }
        }
        $row = $this->rowAt($path);
        if ($row === null) {
            $at = $this->tableAt($path, $settled);

            return $at !== null && $this->frames->isHeld($path, $at, $read[$at]->table);
        }
        [$table, $index, $cell] = $row;
        $form = $read[$table]->rows[$index] ?? null;
        $wanted = $this->flat->tables[$table]->rows[$index];
        if ($form === null || count($read[$table]->rows) !== count($this->flat->tables[$table]->rows)) {
            return false;
        }

        if ($cell === null) {
            return $wanted->equals($form, $this->prints);
        }
        if (!isset($form->cells[$cell]) || $wanted->mark($cell) !== $form->mark($cell)) {
            return false;
        }

        if ($this->prints->same($wanted->cells[$cell] ?? [], $form->cells[$cell])) {
            return true;
        }
        if (!$this->isWhole($path, $wanted, $form, $cell)) {
            return false;
        }
        $this->lost[$table][$index][$cell] ??= $this->lostIn($wanted, $form, $cell, $table);

        return $this->isHeld($path, $this->lost[$table][$index][$cell]);
    }

    /**
     * Whether a value of the cell reads back in a node of its own: a longer text can hold it after a lost comment.
     */
    private function isWhole(string $path, FormRow $wanted, FormRow $read, int $cell): bool
    {
        if (preg_match('~/children/\d+/children/0/children/(\d+)/value$~D', $path, $match) !== 1) {
            return true;
        }
        $item = array_values($wanted->cells[$cell])[(int)$match[1]] ?? null;
        foreach ($read->cells[$cell] as $back) {
            if ($item !== null && $this->prints->same([$item], [$back])) {
                return true;
            }
        }

        return $item === null;
    }

    /**
     * What a cell of the source does not hold, by path.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lostIn(FormRow $wanted, FormRow $read, int $cell, int $table): array
    {
        $alone = '/children/' . $table;
        $supplied = $this->flat->path($alone);
        $named = [];
        foreach (array_keys($this->named) as $path) {
            if (str_starts_with((string)$path, $supplied . '/')) {
                $named[$alone . substr((string)$path, strlen($supplied))] = true;
            }
        }

        return $this->flat->located($this->missing->of($wanted->cells[$cell] ?? [], $read->cells[$cell] ?? [], $named));
    }

    /**
     * Whether the source holds the node at `$path` and all in it, while its cell lost `$lost`.
     *
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $lost
     */
    private function isHeld(string $path, array $lost): bool
    {
        foreach (array_keys($lost) as $other) {
            if (str_starts_with($other . '/', $path . '/') || str_starts_with($path . '/', $other . '/')) {
                return false;
            }
        }

        // A cell that takes in more than its content does not read back itself.
        return $lost !== [];
    }

    /**
     * @param string $path
     * @param array<string, int> $tables The indexes of tables by path.
     */
    private function tableAt(string $path, array $tables): ?int
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($tables[$at])) {
                return $tables[$at];
            }
        }

        return null;
    }

    /**
     * @param string $path
     * @param array<string, true> $nodes
     */
    private function isIn(string $path, array $nodes): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($nodes[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{int, int, int|null}|null The table, the row and the cell that `$path` stands in.
     */
    private function rowAt(string $path): ?array
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($this->rows[$at])) {
                $steps = explode('/', substr($path, strlen($at)), 4);

                return [...$this->rows[$at], ($steps[1] ?? '') === 'children' ? (int)($steps[2] ?? 0) : null];
            }
        }

        return null;
    }

    /**
     * The losses of the cells that no report names.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $kept
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $known
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function unnamed(array $kept, array $read, array $known): array
    {
        $named = [];
        $lost = [];
        $names = [];
        foreach ($kept as $entry) {
            $named += isset($known[(string)$entry->path]) ? [] : $this->withCell((string)$entry->path);
            $at = $this->rowAt((string)$entry->path)[0] ?? null;
            if ($at !== null) {
                $alone = '/children/' . $at;
                $names[$at][$alone . substr((string)$entry->path, strlen($this->flat->path($alone)))] = true;
            }
            if ($entry->code->value === 'structure-unspellable') {
                $lost[(string)$entry->path] = true;
            }
        }
        $found = [];
        foreach ($this->flat->tables as $at => $table) {
            $apart = abs(count($table->rows) - count($read[$at]->rows));
            if ($apart > 0) {
                if ($this->lostRows($table, $lost) < $apart) {
                    $found[] = $this->entries->node($table->table, '/children/' . $at);
                }

                continue;
            }
            array_push($found, ...$this->missingIn($table, $read[$at], $names[$at] ?? []));
        }
        if ($found === []) {
            return [];
        }

        return array_filter(
            array_diff_key($this->flat->located($found), $known, $named),
            fn (string $path): bool => !$this->standsIn($path, $lost),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * What `$read` does not hold of each cell, at paths of the tables on their own.
     *
     * @param \MarkupCarve\Carve\Writer\FormTable $table
     * @param \MarkupCarve\Carve\Writer\FormTable $read
     * @param array<string, true> $named The paths in `$table` that a report names.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function missingIn(FormTable $table, FormTable $read, array $named): array
    {
        $found = [];
        foreach ($table->differing($read, $this->prints) as $index) {
            $isCovering = false;
            foreach ($table->rows[$index]->cells as $cell => $items) {
                $mark = $table->rows[$index]->mark($cell);
                if ($mark === TableCellSpan::Colspan && $isCovering) {
                    // `SpanLosses` finds the lost ones: a join moves the others off their place.
                    continue;
                }
                $isCovering = $mark === null;
                if (isset($named[$table->rows[$index]->path . '/children/' . $cell . '/header'])) {
                    continue;
                }
                $node = $table->rows[$index]->row->children[$cell] ?? null;
                if ($node !== null && isset($read->rows[$index]) && $table->rows[$index]->lacksMark($cell, $read->rows[$index])) {
                    $found[] = $this->entries->field($node, $table->rows[$index]->path . '/children/' . $cell, 'span');

                    continue;
                }
                $back = ($read->rows[$index] ?? null)?->cells[$cell] ?? [];
                if ($this->prints->same($items, $back)) {
                    continue;
                }
                $lost = $this->missing->of($items, $back, $named);
                // A cell that takes in more than its content does not read back itself.
                $path = $table->rows[$index]->contentPath($cell);
                array_push($found, ...($lost === [] ? [$this->entries->node($this->prints->paragraph($items), $path)] : $lost));
            }
        }

        return $found;
    }

    /**
     * The number of rows of `$table` that are lost themselves or with their head, body or foot.
     *
     * @param \MarkupCarve\Carve\Writer\FormTable $table
     * @param array<string, true> $lost
     */
    private function lostRows(FormTable $table, array $lost): int
    {
        return count(array_filter(
            $table->rows,
            fn (FormRow $row): bool => $this->isIn($this->flat->path($row->path), $lost),
        ));
    }

    /**
     * `$path`, the node whose field it is, and the content of the cell that it stands in.
     *
     * @return array<string, true>
     */
    private function withCell(string $path): array
    {
        [$table, $index, $cell] = $this->rowAt($path) ?? [0, 0, null];
        $node = preg_replace('~/(?!attrs$)[a-z]+$~iD', '', $path);

        return $cell === null ? [$path => true]
            : [$path => true, $node => true, $this->flat->path($this->flat->tables[$table]->rows[$index]->contentPath($cell)) => true];
    }

    /**
     * Whether a node of its table above `$path` is one of `$lost`.
     *
     * @param string $path
     * @param array<string, true> $lost
     */
    private function standsIn(string $path, array $lost): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($lost[$at])) {
                return true;
            }
            if (isset($this->rows[$at])) {
                break;
            }
        }

        return false;
    }
}
