<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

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
     * The table and index of each row by its path in the supplied tree.
     *
     * @var array<string, array{int, int}>
     */
    private array $rows = [];

    public function __construct(
        private readonly CellPrints $prints,
        private readonly FlatTables $flat,
        private readonly MissingContent $missing,
        private readonly NodeRead $nodes,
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
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports of the first write.
     * @param array<int, array<int>> $failed The rows that the first write did not give back, by table.
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired The new rows by table and index.
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function with(Node $tree, array $entries, array $failed, array $repaired, array $read): array
    {
        $known = $this->flat->losses();
        $failed = array_map(array_flip(...), $failed);
        $settled = [];
        foreach (array_keys($repaired) as $at) {
            if ($this->flat->tables[$at]->differing($read[$at], $this->prints) === []) {
                $settled[$this->flat->path('/children/' . $at)] = true;
            }
        }
        $kept = [];
        foreach ($entries as $entry) {
            if (!$this->isSettled($entry, $known, $repaired, $settled)) {
                $kept[] = $entry;
            }
        }
        $named = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $kept), true);
        // A refused write names nothing but the refusal.
        foreach ($known as $path => $entry) {
            $row = $this->rowAt($path);
            if ($row !== null && !isset($named[$path]) && ($this->refused || isset($failed[$row[0]][$row[1]]))) {
                $kept[] = $entry;
            }
        }

        return EntryOrder::sort($tree, [...$kept, ...$this->unnamed($kept, $read, $known)]);
    }

    /**
     * Whether `$entry` names what the new source holds.
     *
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> $known
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $repaired
     * @param array<string, true> $settled The paths of the tables with new rows whose every row reads back.
     */
    private function isSettled(Diagnostic $entry, array $known, array $repaired, array $settled): bool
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
            return $this->isIn($path, $settled);
        }
        [$table, $index, $cell] = $row;
        $form = ($repaired[$table][$index] ?? null)?->form;
        if ($form === null) {
            return false;
        }
        $wanted = $this->flat->tables[$table]->rows[$index];

        return $cell === null ? $wanted->equals($form, $this->prints)
            : $this->prints->same($wanted->cells[$cell] ?? [], $form->cells[$cell] ?? []);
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
            // Behind a lost span the cells stand in other columns.
            if ($this->isMoved($table, $read, $index)) {
                continue;
            }
            foreach ($table->rows[$index]->cells as $cell => $items) {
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

    private function isMoved(FormTable $table, FormTable $read, int $index): bool
    {
        return count($table->rows[$index]->cells) !== count($read->rows[$index]->cells ?? [])
            && $table->rows[$index]->hasSpan($this->nodes);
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
