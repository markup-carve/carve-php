<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\WriterBlocks as BlockSpelling;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Writer\Check\TextRequests;

/**
 * C2-W-088, C2-W-146: the rows of a source that a write of their own leaves as they are. Such a write starts from the bare
 * form of a row and adds a backslash where the form does not read back, where a pair of marks could open, or where lint has a
 * finding. A row that stands in its bare form and reads back needs the last two checks alone, and neither writes nor reads it.
 *
 * @internal
 */
final readonly class SettledRows
{
    /**
     * The backslash of a straight quote, which always reads as a curly one, and then that of a tag, which lint always reports.
     * A name with a colon is no such tag: `<a:b>` is an autolink, and its escape can ask for one at another `<` of the cell.
     *
     * @var array<string>
     */
    private const ALONE = ['/(?<!\\\\)\\\\(?=[\'"])/', '%(?<![<\\\\])\\\\(?=</?[A-Za-z][A-Za-z0-9_-]*+(?:[ \t][^<>\x60\\\\|]*+)?>)%'];

    /**
     * An escaped ellipsis and an escaped en dash, each with what it is without the backslash.
     *
     * @var array<array{string, string}>
     */
    private const RUNS = [['/(?<![.\\\\])\\\\\.{3}(?!\.|\\\\\.)/', '...'], ['/(?<![-\\\\])-\\\\-(?!-|\\\\-)/', '--']];

    /**
     * @var string
     */
    private const CODE = '/(?<![`\\\\])(`++).*?(?<!`)\1(?!`)/s';

    /**
     * @var array<string, true> The paths of the rows with a text that could open a pair.
     */
    private array $pairs;

    /**
     * @var list<int> The places in the source where lint asks for an escape, in order.
     */
    private array $findings;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree What `$source` reads as, with positions.
     * @param \MarkupCarve\Carve\Writer\RowPlaces $places The places of `$source`.
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $tables The tables of `$source`.
     */
    public function __construct(
        NodeRead $read,
        string $source,
        Document $tree,
        private RowPlaces $places,
        private array $tables,
    ) {
        $this->pairs = $this->pairRows();
        $this->findings = $this->lintPlaces($read, $source, $tree);
    }

    /**
     * Those of `$rows` that are not known to be settled.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $rows Rows that read back, by table and index.
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    public function open(array $rows): array
    {
        foreach ($rows as $at => $table) {
            $lines = $this->places->of($this->tables[$at]);
            foreach ($table as $index => $row) {
                // The bare form of a row without a backslash that reads back is that row: a write changes nothing else in it.
                if (
                    isset($lines[$index]) && !$this->asks($row, $lines[$index])
                    && !str_contains($this->withoutKnown($this->places->lines($lines[$index])) ?? Atom::ESCAPE, Atom::ESCAPE)
                ) {
                    unset($rows[$at][$index]);
                }
            }
        }

        return array_filter($rows);
    }

    /**
     * Those of `$rows`, which `open()` gave, that do not stand in their bare form.
     *
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>> $rows Rows that read back, by table and index.
     * @param array<int, array<int, int|null>> $indexes The index of each row of the tables in `$bare`, null for an added one.
     * @param string $bare The bare form of the rows, in tables of their own.
     *
     * @return array<int, array<int, \MarkupCarve\Carve\Writer\FormRow>>
     */
    public function beside(array $rows, array $indexes, string $bare): array
    {
        $forms = $this->rowsOf($bare);
        if (count($forms) !== array_sum(array_map(count(...), $indexes))) {
            return $rows;
        }
        $next = 0;
        foreach ($indexes as $at => $places) {
            $lines = $this->places->of($this->tables[$at]);
            foreach ($places as $index) {
                $form = implode("\n", $forms[$next++]);
                if (
                    $index !== null && isset($lines[$index]) && !$this->asks($rows[$at][$index], $lines[$index])
                    && $this->withoutKnown($this->places->lines($lines[$index])) === $form
                ) {
                    unset($rows[$at][$index]);
                }
            }
        }

        return array_filter($rows);
    }

    /**
     * The source of a row without the backslashes at marks that always take one. Where a cell escapes a run of dots or
     * hyphens, the write can escape each other one in it: null for a row with another one.
     *
     * @param array<string> $lines
     */
    private function withoutKnown(array $lines): ?string
    {
        $source = (string)preg_replace(self::ALONE, '', implode("\n", $lines));
        foreach (self::RUNS as [$escaped, $run]) {
            if (preg_match($escaped, $source) !== 1) {
                continue;
            }
            // A continuation line goes on in the cells above it.
            if (str_contains($source, "\n")) {
                return null;
            }
            // A pipe behind a backslash splits no cell, and one in code leaves the code open in the part before it.
            $cells = (array)preg_split('/(?<!\\\\)\|/', $source);
            foreach ($cells as $at => $cell) {
                // A cell too long for the pattern stays open.
                if (str_contains(preg_replace(self::CODE, '', (string)$cell) ?? '`', '`')) {
                    return null;
                }
                $cells[$at] = (string)preg_replace($escaped, $run, (string)$cell, -1, $count);
                if ($count > 0 && substr_count($cells[$at], $run[0]) !== $count * strlen($run)) {
                    return null;
                }
            }
            $source = implode('|', $cells);
        }

        return $source;
    }

    /**
     * Whether a text of the row could open a pair, or lint has a finding in it.
     *
     * @param \MarkupCarve\Carve\Writer\FormRow $row
     * @param array{int, int} $place
     */
    private function asks(FormRow $row, array $place): bool
    {
        if (isset($this->pairs[$row->path])) {
            return true;
        }
        $low = 0;
        $high = count($this->findings);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->findings[$middle] < $place[0]) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return isset($this->findings[$low]) && $this->findings[$low] <= $place[1];
    }

    /**
     * The lines of each row of `$source`, which holds pipe tables that stand in no other block.
     *
     * @return list<non-empty-list<string>>
     */
    private function rowsOf(string $source): array
    {
        $rows = [];
        foreach (explode("\n", $source) as $line) {
            if (str_starts_with($line, BlockSpelling::PIPE)) {
                $rows[] = [$line];
            } elseif (str_starts_with($line, '+') && $rows !== []) {
                $rows[count($rows) - 1][] = $line;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, true>
     */
    private function pairRows(): array
    {
        $rows = [];
        foreach ($this->tables as $table) {
            $path = isset($table->rows[0]) ? dirname($table->rows[0]->path, 4) : '';
            foreach (Text::treePairOpeners($table->table, []) as $text => $_) {
                $rows[$path . implode('/', array_slice(explode('/', $text), 0, 5))] = true;
            }
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    private function lintPlaces(NodeRead $read, string $source, Document $tree): array
    {
        $holders = [];
        foreach ($this->tables as $table) {
            $holders[(int)(explode('/', $table->rows[0]->path ?? '')[2] ?? -1)] = true;
        }
        $blocks = (new TextRequests($read))->blocks($tree, $source, $holders);
        $found = [];
        foreach ($blocks === [] ? [] : (new Linter())->writerFindings($source, $tree, blocks: $blocks) as $entry) {
            if ($entry->range !== null) {
                $found[] = $entry->range->startOffset;
            }
        }
        sort($found);

        return $found;
    }
}
