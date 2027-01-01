<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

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
        $this->reports = [];
        foreach ($result->diagnostics as $entry) {
            $this->reports[$entry->code->value . ' ' . $entry->path] = $entry;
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
            $isNamed = $this->nameTaken((string)$row, $rows[$row], count($rows[$row]->children) - count($after[$at]->children)) || $isNamed;
        }
        if ($isNamed) {
            $entry = $this->entries->field($table, $path, 'columns');
            $this->reports[$entry->code->value . ' ' . $entry->path] = $entry;
        }
    }

    /**
     * Names the `$count` cells of `$row` behind the one that took them in, and no longer that one where a loss in it is named.
     *
     * @return bool Whether the row shows which cells are gone.
     */
    private function nameTaken(string $path, TableRow $row, int $count): bool
    {
        $taking = null;
        foreach ($count > 0 ? array_keys($row->children) : [] as $at) {
            if (isset($this->reports["structure-unspellable $path/children/$at/children/0"])) {
                $taking = $at;

                break;
            }
        }
        if ($taking === null || !isset($row->children[$taking + $count])) {
            return false;
        }
        for ($at = $taking + 1; $at <= $taking + $count; $at++) {
            $cell = "$path/children/$at";
            $this->reports = array_diff_key($this->reports, $this->inside($cell));
            $this->reports["structure-unspellable $cell"] ??= $this->entries->node($row->children[$at], $cell);
        }
        $content = "$path/children/$taking/children/0";
        if ($this->inside($content) !== []) {
            unset($this->reports["structure-unspellable $content"]);
        }

        return true;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> The reports of what stands below `$path`.
     */
    private function inside(string $path): array
    {
        return array_filter(
            $this->reports,
            static fn (Diagnostic $entry): bool => str_starts_with((string)$entry->path, $path . '/'),
        );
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
