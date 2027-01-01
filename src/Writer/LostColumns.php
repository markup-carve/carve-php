<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * C2-W-117, C2-W-124: the columns that a table of the source lacks since a cell took in the next one. A write that stops at
 * another loss does not compare the table, so the reports name the cell that stands and what was in the one that is gone.
 *
 * @internal
 */
final class LostColumns
{
    private readonly LossEntry $entries;

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $reports = [];

    /**
     * The keys of the reports below each cell.
     *
     * @var array<string, list<string>>
     */
    private array $inCells = [];

    public function __construct(private readonly NodeRead $read)
    {
        $this->entries = new LossEntry();
    }

    /**
     * The result of `$written`, the write of `$tree`, with the lost columns and cells named.
     */
    public function with(Document $tree, ReadWrite $written): WriteResult
    {
        $result = $written->result;
        $tables = $result->diagnostics === [] ? [] : (new TableList($this->read, $tree, $result->diagnostics))->tables;
        if ($tables === []) {
            return $result;
        }
        $this->reports = $this->inCells = [];
        foreach ($result->diagnostics as $entry) {
            $key = $entry->code->value . ' ' . $entry->path;
            $this->reports[$key] = $entry;
            $this->noteCell($key, (string)$entry->path, $tables);
        }
        $before = $this->reports;
        $read = array_values((new TableList($this->read, $written->source()))->tables);
        foreach (count($read) === count($tables) ? array_keys($tables) : [] as $at => $path) {
            $path = (string)$path;
            if (count($read[$at]->columns) < count($tables[$path]->columns) && !isset($this->reports["field-unspellable $path/columns"])) {
                $this->compare($path, $tables[$path], $read[$at]);
            }
        }

        return $this->reports === $before ? $result
            : new WriteResult($result->source, EntryOrder::sort($tree, array_values($this->reports)));
    }

    private function compare(string $path, Table $table, Table $read): void
    {
        $rows = $this->rows($table, $path);
        $after = array_values($this->rows($read, ''));
        if (count($rows) !== count($after)) {
            return;
        }
        $isNamed = false;
        foreach (array_keys($rows) as $at => $row) {
            $isNamed = $this->nameTaken((string)$row, $rows[$row], $after[$at]) || $isNamed;
        }
        if ($isNamed) {
            $entry = $this->entries->field($table, $path, 'columns');
            $this->reports[$entry->code->value . ' ' . $entry->path] = $entry;
        }
    }

    /**
     * @param string $key
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Ast\Node\Table> $tables
     */
    private function noteCell(string $key, string $path, array $tables): void
    {
        $steps = explode('/', $path);
        $prefix = '';
        foreach ($steps as $at => $step) {
            $prefix .= $at === 0 ? '' : '/' . $step;
            if (isset($tables[$prefix], $steps[$at + 7]) && $steps[$at + 1] === 'children') {
                $this->inCells[$prefix . '/' . implode('/', array_slice($steps, $at + 1, 6))][] = $key;
            }
        }
    }

    /**
     * Names the cells of `$row` that `$read` lacks behind those that took them in, and no longer a taking one where a loss
     * in it is named.
     *
     * @return bool Whether the row shows which cells are gone.
     */
    private function nameTaken(string $path, TableRow $row, TableRow $read): bool
    {
        $taken = $this->taken($path, $row, $read);
        foreach ($taken as $taking => $count) {
            for ($at = $taking + 1; $at <= $taking + $count; $at++) {
                $cell = "$path/children/$at";
                foreach ($this->inCells[$cell] ?? [] as $key) {
                    unset($this->reports[$key]);
                }
                $this->reports["structure-unspellable $cell"] ??= $this->entries->node($row->children[$at], $cell);
            }
            $this->keepFields("$path/children/$taking");
        }

        return $taken !== [];
    }

    /**
     * The nodes of a cell that stands are in the source where a loss inside them is named.
     */
    private function keepFields(string $cell): void
    {
        $outer = [];
        foreach ($this->inCells[$cell] ?? [] as $key) {
            $path = isset($this->reports[$key]) ? (string)$this->reports[$key]->path : '';
            $path = substr($path, 0, (int)strrpos($path, '/'));
            while (str_starts_with($path, $cell . '/')) {
                $outer[$path] = true;
                $path = substr($path, 0, (int)strrpos($path, '/'));
            }
        }
        foreach (array_keys($outer) as $path) {
            unset($this->reports["structure-unspellable $path"]);
        }
    }

    /**
     * @return array<int, int> How many cells each taking cell took in, or none where the row does not show it.
     */
    private function taken(string $path, TableRow $row, TableRow $read): array
    {
        $size = count($row->children);
        $missing = $size - count($read->children);
        if ($missing < 1) {
            return [];
        }
        $cells = $this->shapes($row);
        $back = $this->shapes($read);
        $taken = [];
        $gone = 0;
        foreach ($back as $at => $shape) {
            $cell = $cells[$at + $gone];
            // The cell that took in others holds them behind its own content.
            if ($shape === $cell || !str_starts_with($shape, $cell)) {
                continue;
            }
            $next = $back[$at + 1] ?? null;
            for ($count = 1; $count <= $missing - $gone; $count++) {
                $behind = $cells[$at + $gone + $count + 1] ?? null;
                if ($next === null ? $behind === null : $behind !== null && str_starts_with($next, $behind)) {
                    $taken[$at + $gone] = $count;
                    $gone += $count;

                    break;
                }
            }
        }
        if ($gone === $missing) {
            return $taken;
        }
        foreach (array_keys($row->children) as $at) {
            if (isset($this->reports["structure-unspellable $path/children/$at/children/0"])) {
                return $at + $missing < $size ? [$at => $missing] : [];
            }
        }

        return [];
    }

    /**
     * @return list<string> What each cell holds, without the fields that can be lost.
     */
    private function shapes(TableRow $row): array
    {
        $shapes = [];
        foreach ($row->children as $cell) {
            $shape = '';
            foreach ($this->read->childList($cell) as $child) {
                $shape .= "\n" . $child::class;
                foreach ($child instanceof CellParagraph ? $child->children : [] as $node) {
                    $shape .= "\n" . $node::class . ' ' . PlainText::of([$node]);
                }
            }
            $shapes[] = $shape;
        }

        return $shapes;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node\TableRow> By path.
     */
    private function rows(Table $table, string $path): array
    {
        $rows = [];
        foreach ($table->children as $g => $group) {
            foreach ($this->read->childList($group) as $r => $row) {
                if ($row instanceof TableRow) {
                    $rows["$path/children/$g/children/$r"] = $row;
                }
            }
        }

        return $rows;
    }
}
