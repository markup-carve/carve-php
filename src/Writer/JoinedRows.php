<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterBlocks as BlockSpelling;

/**
 * Tells the rows that escapes can repair from the rows that no escape gives back, without a write of these: each cell is
 * written alone, and the sources of the cells of a row are read side by side.
 *
 * @internal
 */
final class JoinedRows
{
    /**
     * The ASCII marks, each of which can take an escape.
     *
     * @var string
     */
    private const MARKS = '!../:..@[..`{..~';

    /**
     * Each distinct cell as its own source reads, with that source, which is null over more than one line.
     *
     * @var array<string, array{array<\MarkupCarve\Carve\Writer\CellItem>, string|null}>
     */
    private array $cells = [];

    /**
     * The source of the definitions.
     */
    private string $tail = '';

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\CellPrints $prints
     * @param \Closure(array<\MarkupCarve\Carve\Ast\Node\Table>): array{string, array<int, \MarkupCarve\Carve\Writer\FormTable>} $write
     *   The source of tables on their own, and the tables it reads as.
     * @param \Closure(string): array<int, \MarkupCarve\Carve\Writer\FormTable> $parse
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly CellPrints $prints,
        private readonly Closure $write,
        private readonly Closure $parse,
    ) {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     *
     * @return array<int, \MarkupCarve\Carve\Writer\FormRow> Each row with its cells as their own source reads, or as the
     *   whole row reads where no escape can give back these cells. Cells that the row takes in are empty there.
     */
    public function forms(array $rows): array
    {
        [$forms, $joined] = $this->joined($rows);
        $open = [];
        foreach ($forms as $at => $form) {
            if (isset($joined[$at]) && !$form->equals($joined[$at], $this->prints)) {
                $open[$at] = $this->withoutMarks($form);
            }
        }
        if ($open === []) {
            return $forms;
        }
        // A text of letters needs no escape, so a row that is lost with such texts is lost with every escape.
        [$plain, $read] = $this->joined($open);
        foreach (array_keys($open) as $at) {
            $cells = $joined[$at]->cells;
            if (
                isset($read[$at]) && !$plain[$at]->equals($read[$at], $this->prints)
                && $cells !== [] && count($cells) <= count($forms[$at]->cells)
            ) {
                // The marks behind a cell that is taken in stand in other columns.
                $row = $forms[$at]->isBare($this->read) ? $joined[$at]->row : $forms[$at]->row;
                $forms[$at] = new FormRow($row, $forms[$at]->path, array_pad($cells, count($forms[$at]->cells), []), $joined[$at]->line);
            }
        }

        return $forms;
    }

    /**
     * The rows of `$rows` that do not read back with an escape in front of every mark of their texts either, each as it
     * reads then. A row with a cell whose fully escaped source is not known to read back is left out.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows The rows that `forms()` gave.
     *
     * @return array<int, \MarkupCarve\Carve\Writer\FormRow>
     */
    public function lost(array $rows): array
    {
        $lines = [];
        $sources = [];
        $cells = [];
        foreach ($rows as $at => $row) {
            $escaped = $this->escapedCells($row);
            if ($escaped === null) {
                continue;
            }
            $sources[$at] = $escaped;
            $lines[] = $this->line($escaped);
            foreach ($escaped as $cell => $source) {
                $cells[$this->line([$source])] = $row->cells[$cell];
            }
        }
        if ($lines === []) {
            return [];
        }
        $tables = ($this->parse)(implode("\n\n", [...$lines, implode("\n", array_keys($cells))]) . "\n" . $this->tail);
        $alone = $tables[count($lines)]->rows ?? [];
        if (count($tables) !== count($lines) + 1 || count($alone) !== count($cells)) {
            return [];
        }
        $known = [];
        foreach (array_keys($cells) as $at => $line) {
            $known[$line] = count($alone[$at]->cells) === 1 && $this->prints->same($cells[$line], $alone[$at]->cells[0]);
        }
        $lost = [];
        foreach (array_keys($sources) as $place => $at) {
            $isKnown = array_filter($sources[$at], fn (string $source): bool => !$known[$this->line([$source])]) === [];
            $read = $tables[$place]->rows;
            if ($isKnown && count($read) === 1 && !$rows[$at]->equals($read[0], $this->prints)) {
                $lost[$at] = $read[0];
            }
        }

        return $lost;
    }

    /**
     * The sources of the cells of a row with an escape in front of each mark, null where a cell needs a write for that.
     *
     * @return array<int, string>|null
     */
    private function escapedCells(FormRow $row): ?array
    {
        $sources = [];
        foreach ($row->cells as $cell => $items) {
            $node = count($items) === 1 ? $items[array_key_first($items)]->node : null;
            $source = $node instanceof Text ? addcslashes($node->value, self::MARKS) : $this->markless($items);
            if ($source === null || $row->mark($cell) !== null) {
                return null;
            }
            $sources[$cell] = $source;
        }

        return $sources;
    }

    /**
     * The known source of a cell whose texts hold no mark, null for any other one.
     *
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     */
    private function markless(array $items): ?string
    {
        foreach ($items as $item) {
            if ($this->letters($item->node) !== $item->node) {
                return null;
            }
        }

        return $items === [] ? '' : $this->cells[$this->prints->of($this->prints->paragraph($items))][1] ?? null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     *
     * @return array{array<int, \MarkupCarve\Carve\Writer\FormRow>, array<int, \MarkupCarve\Carve\Writer\FormRow>} The rows
     *   with each cell as its own source reads, and as the sources of their cells read side by side. A row with a cell
     *   over more than one line is not in the second list.
     */
    private function joined(array $rows): array
    {
        $keys = $this->keys($rows);
        $lines = [];
        $above = [];
        foreach ($rows as $at => $row) {
            $forms = $row->cells;
            $sources = [];
            foreach ($keys[$at] as $cell => $key) {
                [$forms[$cell], $sources[]] = $this->cells[$key];
            }
            $rows[$at] = $row->withCells($forms);
            if ($sources !== [] && !in_array(null, $sources, true)) {
                $lines[$at] = $this->line($sources);
                // A row span needs a row above its mark.
                $above[$at] = in_array(BlockSpelling::ROWSPAN, $sources, true)
                    ? $this->line(array_fill(0, count($sources), 'x')) . "\n" : '';
            }
        }
        $sources = array_map(static fn (string $line, string $row): string => $row . $line, $lines, $above);
        $tables = $lines === [] ? [] : ($this->parse)(implode("\n\n", $sources) . "\n" . $this->tail);
        $joined = [];
        foreach (array_keys($lines) as $place => $at) {
            $read = count($tables) === count($lines) ? $tables[$place]->rows : [];
            if (count($read) === ($above[$at] === '' ? 1 : 2)) {
                $row = $read[count($read) - 1];
                $joined[$at] = $row->withCells($row->cells, $lines[$at]);
            }
        }

        return [$rows, $joined];
    }

    /**
     * @param array<string|null> $sources
     */
    private function line(array $sources): string
    {
        return BlockSpelling::PIPE . ' ' . implode(' ' . BlockSpelling::PIPE . ' ', $sources) . ' ' . BlockSpelling::PIPE;
    }

    /**
     * Fills `$cells` with the cells of `$rows`.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormRow> $rows
     *
     * @return array<int, array<int, string>> The keys in `$cells` by row and cell.
     */
    private function keys(array $rows): array
    {
        $keys = [];
        $open = [];
        foreach ($rows as $at => $row) {
            $keys[$at] = [];
            foreach ($row->cells as $cell => $items) {
                $mark = $row->mark($cell);
                if ($mark !== null) {
                    $keys[$at][$cell] = $mark->value;
                    $this->cells[$mark->value] = [[], $mark === TableCellSpan::Colspan ? BlockSpelling::COLSPAN : BlockSpelling::ROWSPAN];

                    continue;
                }
                $key = $items === [] ? '' : $this->prints->of($this->prints->paragraph($items));
                $keys[$at][$cell] = $key;
                if (!isset($this->cells[$key])) {
                    $plain = $this->plain($items);
                    $this->cells[$key] = [$items, $plain];
                    if ($plain === null) {
                        $open[$key] = $items;
                    }
                }
            }
        }
        $read = $open === [] ? [] : $this->alone($open);
        // A cell with a loss keeps the escapes of the others in its table from being tried.
        $lost = [];
        foreach (count($open) < 2 ? [] : $open as $key => $items) {
            if (!$this->prints->same($items, $read[$key][0] ?? [])) {
                $lost[$key] = $items;
            }
        }
        $this->cells = array_replace($this->cells, $read, $lost === [] ? [] : $this->alone($lost, true));

        return $keys;
    }

    /**
     * The source of a cell that holds words alone, which needs no write.
     *
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     */
    private function plain(array $items): ?string
    {
        $node = $items === [] ? null : $items[array_key_first($items)]->node;
        if ($node === null) {
            return '';
        }

        return count($items) === 1 && $node instanceof Text && preg_match('/^[a-z\d]++(?: [a-z\d]++)*+$/iD', $node->value) === 1
            ? $node->value : null;
    }

    /**
     * @param array<string, array<\MarkupCarve\Carve\Writer\CellItem>> $cells
     * @param bool $apart Whether each cell is written in a table of its own.
     *
     * @return array<string, array{array<\MarkupCarve\Carve\Writer\CellItem>, string|null}> The cells as in `$this->cells`.
     */
    private function alone(array $cells, bool $apart = false): array
    {
        $rows = [];
        foreach ($cells as $items) {
            $rows[] = new TableRow([new TableCell([$this->prints->paragraph($items)], false)]);
        }
        $height = $apart ? 1 : max(1, count($rows));
        $nodes = [];
        foreach (array_chunk($rows, $height) as $part) {
            $nodes[] = new Table([new TableBody($part)], [new TableColumn()]);
        }
        [$source, $tables] = ($this->write)($nodes);
        if (count($tables) < count($nodes)) {
            return [];
        }
        $places = new RowPlaces($source);
        $read = [];
        $end = strlen($source);
        foreach (array_chunk(array_keys($cells), $height) as $place => $keys) {
            $table = $tables[$place];
            if (count($table->rows) !== count($keys)) {
                continue;
            }
            $found = $places->of($table);
            $end = $found[count($keys) - 1][1] ?? strlen($source);
            foreach ($keys as $at => $key) {
                if (isset($found[$at]) && count($table->rows[$at]->cells) === 1) {
                    $lines = $places->lines($found[$at]);
                    $read[$key] = [$table->rows[$at]->cells[0], isset($lines[1]) ? null : trim(substr($lines[0], 1, -1), ' ')];
                }
            }
        }
        $this->tail = substr($source, $end);

        return $read;
    }

    private function withoutMarks(FormRow $row): FormRow
    {
        $cells = [];
        foreach ($row->cells as $at => $items) {
            $cells[$at] = [];
            foreach ($items as $item) {
                $cells[$at][] = new CellItem($this->letters($item->node), $item->origins);
            }
        }

        return $row->withCells($cells);
    }

    /**
     * `$node` with a letter for each punctuation mark of its texts.
     */
    private function letters(Node $node): Node
    {
        if ($node instanceof Text) {
            $letters = (string)preg_replace('/[[:punct:]]/', 'x', $node->value);

            return $letters === $node->value ? $node : $this->read->text($letters);
        }
        $changes = [];
        foreach (['children', 'pairs', 'base', 'annotation'] as $field) {
            $nodes = $this->read->nodes($node, $field) ?? [];
            $letters = array_map($this->letters(...), $nodes);
            if ($letters !== $nodes) {
                $changes[$field] = $letters;
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }
}
