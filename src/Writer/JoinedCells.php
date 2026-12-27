<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-117: the reports of table cells that a code span joins. A backslash does not keep a backtick from closing a span,
 * so an escape that `StrayCode` adds can close one that starts in the cell before it.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class JoinedCells
{
    private readonly NodeRead $read;

    private readonly LossEntry $entries;

    private readonly RowLayouts $layouts;

    private readonly ReadonlyInput $input;

    /**
     * @var array<string, true> The paths that a report names.
     */
    private readonly array $known;

    /**
     * The rows of the source before and after its cells were joined.
     *
     * @var array<\MarkupCarve\Carve\Writer\HeldRow>
     */
    private array $before = [];

    /**
     * @var array<\MarkupCarve\Carve\Writer\HeldRow>
     */
    private array $after = [];

    /**
     * The supplied row of each row of the source, null where it is not known or stands in a reported node.
     *
     * @var array<\MarkupCarve\Carve\Writer\HeldRow|null>
     */
    private array $supplied = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree The supplied tree.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The reports of its write.
     * @param \Closure(string): string $clean Takes the escapes and their stand-ins out of a value of either source.
     */
    public function __construct(private readonly Document $tree, array $diagnostics, private readonly Closure $clean)
    {
        $this->read = new NodeRead();
        $this->entries = new LossEntry();
        $this->layouts = new RowLayouts($this->read);
        $this->input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
        $known = [];
        foreach ($diagnostics as $entry) {
            $known[(string)$entry->path] = true;
        }
        $this->known = $known;
    }

    /**
     * The reports of the supplied cells that are cells of `$written` and no more of `$source`, and of the columns and row
     * spans that went with them. A row that does not show which cells they are has none.
     *
     * @param \Closure(): \MarkupCarve\Carve\Ast\Node\Document $written The read of the source with stand-ins, which join
     *   nothing.
     * @param \MarkupCarve\Carve\Ast\Node\Document $source The read of the source.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> By path.
     */
    public function losses(Closure $written, Document $source): array
    {
        $held = (new HeldRows($this->read, $this->tree))->rows;
        $open = array_values(array_filter($held, fn (HeldRow $row): bool => !$this->isCovered($row->path)));
        if ($open === []) {
            return [];
        }
        $this->after = (new HeldRows($this->read, $source))->rows;
        if ($this->hasSameCells($held)) {
            return [];
        }
        $this->before = (new HeldRows($this->read, $written()))->rows;
        if (count($this->before) !== count($this->after) || $this->hasSameCells($this->before)) {
            return [];
        }
        $this->supplied = $this->suppliedRows($held, $open);
        $losses = [];
        $joined = [];
        $taken = [];
        foreach ($this->before as $at => $was) {
            $taken[$at] = $this->supplied[$at] === null ? null : $this->takenCells($was, $this->after[$at]);
            $found = $taken[$at] === null ? [] : $this->rowLosses($at, $taken[$at]);
            if ($found !== []) {
                $joined[$was->tablePath] = true;
            }
            foreach ($found as $path => $entry) {
                $losses[$path] = $entry;
            }
        }
        foreach ($this->before as $at => $was) {
            foreach (isset($joined[$was->tablePath]) ? $this->spanLosses($at, $taken[$at] ?? []) : [] as $path => $entry) {
                $losses[$path] = $entry;
            }
        }

        return $losses;
    }

    /**
     * Whether a report names a node around `$path`: it counts for what is below it.
     */
    private function isCovered(string $path): bool
    {
        for ($at = strrpos($path, '/'); $at > 0; $at = strrpos($path, '/')) {
            $path = substr($path, 0, $at);
            if (isset($this->known[$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the source holds as many cells in each row as `$rows`, and no mark of a span that joins nothing.
     *
     * @param array<\MarkupCarve\Carve\Writer\HeldRow> $rows
     */
    private function hasSameCells(array $rows): bool
    {
        if (count($rows) !== count($this->after)) {
            return false;
        }
        foreach ($rows as $at => $row) {
            $places = $this->after[$at]->contentPlaces();
            if (count($row->contentPlaces()) !== count($places) || array_filter($places, $this->after[$at]->isRowMark(...)) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * A reported block can hold rows in the tree that the source has none for. Then a row stands for the only equal one.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\HeldRow> $held The rows of the tree.
     * @param array<\MarkupCarve\Carve\Writer\HeldRow> $open Those that stand in no reported node.
     *
     * @return array<\MarkupCarve\Carve\Writer\HeldRow|null>
     */
    private function suppliedRows(array $held, array $open): array
    {
        $isOpen = fn (?HeldRow $row): ?HeldRow => $row === null || $this->isCovered($row->path) ? null : $row;
        $paths = array_map(static fn (HeldRow $row): string => $row->path, $held);
        $places = $this->standing($paths, count($this->before))
            ?? $this->standing(array_filter($paths, fn (string $path): bool => !$this->isCovered($path)), count($this->before));
        if ($places !== null) {
            return array_map(static fn (int $at): ?HeldRow => $isOpen($held[$at]), $places);
        }
        $equal = [];
        foreach ($open as $row) {
            $equal[$this->keyOf($row->row)][] = $row;
        }

        return array_map(function (HeldRow $row) use ($equal): ?HeldRow {
            $rows = $equal[$this->keyOf($row->row)] ?? [];

            return count($rows) === 1 ? $rows[0] : null;
        }, $this->before);
    }

    /**
     * The keys of the `$count` paths of `$paths` that a source holds. A report can name a node that still stands in it.
     *
     * @param array<int, string> $paths
     * @param int $count
     *
     * @return array<int>|null
     */
    private function standing(array $paths, int $count): ?array
    {
        $held = count($paths) === $count ? $paths : array_filter($paths, fn (string $path): bool => !isset($this->known[$path]));

        return count($held) === $count ? array_keys($held) : null;
    }

    /**
     * What tells a node apart in either source.
     */
    private function keyOf(Node $node, bool $withRowspan = true): string
    {
        $value = $this->input->subtree($node);
        if (!$withRowspan) {
            unset($value['rowspan']);
        }

        return TreeEquality::fingerprint($this->cleaned($value));
    }

    /**
     * @param array<DecodedValue> $value
     *
     * @return array<DecodedValue>
     */
    private function cleaned(array $value): array
    {
        foreach ($value as $name => $item) {
            if (is_string($item)) {
                $value[$name] = ($this->clean)($item);
            } elseif (is_array($item)) {
                $value[$name] = $this->cleaned($item);
            }
        }

        return $value;
    }

    /**
     * The keys of the cells of `$row` without their row spans: a cell that moves off the column of its `^` is the same one.
     *
     * @return array<string>
     */
    private function cellKeys(HeldRow $row): array
    {
        $keys = [];
        foreach ($row->cells as $at => $cell) {
            $keys[] = $row->isRowMark($at) ? '' : $this->keyOf($cell, false);
        }

        return $keys;
    }

    /**
     * The places of the cells of `$was` that one cell of `$now` took in, null where none or more than one cell did.
     *
     * @return array<int>|null
     */
    private function takenCells(HeldRow $was, HeldRow $now): ?array
    {
        $count = count($was->cells) - count($now->cells);
        if ($count <= 0) {
            return null;
        }
        $wanted = $this->cellKeys($was);
        $read = $this->cellKeys($now);
        $first = 0;
        foreach ($read as $first => $key) {
            if ($key !== $wanted[$first]) {
                break;
            }
        }
        $isJoined = $read !== [] && $read[$first] !== $wanted[$first]
            && array_slice($read, $first + 1) === array_slice($wanted, $first + 1 + $count);

        return $isJoined ? range($first + 1, $first + $count) : null;
    }

    /**
     * The place in the source with stand-ins of each supplied content cell that it holds.
     *
     * @return array<int, int>|null
     */
    private function writtenPlaces(HeldRow $placed, HeldRow $was): ?array
    {
        $own = $placed->contentPlaces();
        $layout = $this->layouts->of($placed);
        $written = $layout !== null && $layout->width === count($was->cells)
            ? array_values(array_intersect_key($layout->places, array_flip($own)))
            : $was->contentPlaces();
        $held = $this->standing(array_map(static fn (int $at): string => "$placed->path/children/$at", $own), count($written));

        return $held === null ? null : array_combine(array_map(static fn (int $cell): int => $own[$cell], $held), $written);
    }

    /**
     * The reports of the cells `$taken` of the row `$index`, and of the columns that went with them.
     *
     * @param int $index
     * @param array<int> $taken
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function rowLosses(int $index, array $taken): array
    {
        $placed = $this->supplied[$index] ?? null;
        $was = $this->before[$index];
        $places = $placed === null ? null : $this->writtenPlaces($placed, $was);
        if ($placed === null || $places === null) {
            return [];
        }
        $losses = [];
        if (count($was->table->columns) !== count($this->after[$index]->table->columns)) {
            $entry = $this->entries->field($placed->table, $placed->tablePath, 'columns');
            $losses[(string)$entry->path] = $entry;
        }
        foreach (array_intersect($places, $taken) as $at => $place) {
            $path = "$placed->path/children/$at";
            $losses[$path] = $this->entries->node($placed->cells[$at], $path);
        }
        foreach ($this->columnSpanLosses($placed, $was, array_fill_keys($taken, true)) as $entry) {
            $losses[(string)$entry->path] = $entry;
        }

        return $losses;
    }

    /**
     * The reports of the column spans whose marks another cell took in: each at its mark, or at the count of a cell whose
     * marks the tree does not hold.
     *
     * @param \MarkupCarve\Carve\Writer\HeldRow $placed
     * @param \MarkupCarve\Carve\Writer\HeldRow $was
     * @param array<int, true> $taken
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function columnSpanLosses(HeldRow $placed, HeldRow $was, array $taken): array
    {
        $layout = $this->layouts->of($placed);
        if ($layout === null || $layout->width !== count($was->cells)) {
            return [];
        }
        $supplied = array_flip($layout->places);
        $losses = [];
        $covering = null;
        foreach ($was->cells as $place => $cell) {
            if ($cell->span === null) {
                $covering = $place;
            }
            // The report of a whole cell takes in its span.
            if ($cell->span !== TableCellSpan::Colspan || !isset($taken[$place]) || $covering === null || isset($taken[$covering])) {
                continue;
            }
            $at = $supplied[$place] ?? $supplied[$covering] ?? null;
            if ($at !== null) {
                $field = isset($supplied[$place]) ? 'span' : 'colspan';
                $losses[] = $this->entries->field($placed->cells[$at], "$placed->path/children/$at", $field);
            }
        }

        return $losses;
    }

    /**
     * The reports of the row spans that start in the row `$index` and that a join cut short: each at its mark, or at the
     * count of a cell whose marks the tree does not hold.
     *
     * @param int $index
     * @param array<int> $taken The cells of the row that another one took in.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function spanLosses(int $index, array $taken): array
    {
        $placed = $this->supplied[$index] ?? null;
        $spans = $placed === null ? [] : $this->layouts->of($placed)->spans ?? [];
        $places = $placed === null || $spans === [] ? null : $this->writtenPlaces($placed, $this->before[$index]);
        if ($placed === null || $places === null) {
            return [];
        }
        $losses = [];
        $left = array_flip(array_values(array_diff(array_keys($this->before[$index]->cells), $taken)));
        foreach (array_intersect_key($spans, $places) as $at => $marks) {
            $place = $left[$places[$at]] ?? null;
            $isTaken = $place === null;
            $kept = $isTaken ? 1 : $this->after[$index]->cells[$place]->rowspan ?? 1;
            $isNamed = $isTaken || isset($this->known["$placed->path/children/$at/span"]);
            foreach (array_slice($marks, $kept - 1) as $step => $mark) {
                $entry = $mark === null
                    ? ($isNamed ? null : $this->entries->field($placed->cells[$at], "$placed->path/children/$at", 'rowspan'))
                    : $this->markLoss($this->supplied[$index + $kept + $step] ?? null, $mark);
                if ($entry !== null) {
                    $losses[(string)$entry->path] = $entry;
                }
            }
        }

        return $losses;
    }

    private function markLoss(?HeldRow $row, int $mark): ?Diagnostic
    {
        $cell = $row?->cells[$mark] ?? null;

        return $row === null || $cell === null ? null : $this->entries->field($cell, "$row->path/children/$mark", 'span');
    }
}
