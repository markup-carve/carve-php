<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Table\TableParser;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-T-085: the cells a GFM table row has beyond the columns of its header do not reach the tree, so each such row is
 * reported.
 *
 * @internal
 */
final class GfmExcessCells
{
    /**
     * What `TableParser::split()` trims from a row; it reads a NUL as U+FFFD.
     *
     * @var string
     */
    private const SPACE = " \t\n\r\v";

    /**
     * @var string
     */
    private const FOREIGN_TYPE = 'tableRow';

    /**
     * @var array<array{line: int, row: int, columns: int, prefix: int}>
     */
    private array $rows = [];

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function reportedIn(array $diagnostics): bool
    {
        foreach ($diagnostics as $d) {
            if ($d->foreignType === self::FOREIGN_TYPE && $d->code->value === 'import-structure-repaired') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a row has more cells than its table has columns. The library reads a form feed behind the last pipe as
     * one more cell; GFM counts it as space.
     */
    public function exceeds(string $row, int $columns): bool
    {
        $row = rtrim(ltrim($row), self::SPACE . "\f");
        // Escaped pipes only lower the count, so most rows need no split.
        $most = substr_count($row, '|') + 1 - (int)str_starts_with($row, '|') - (int)str_ends_with($row, '|');

        return $most > $columns && count(TableParser::split($row)) > $columns;
    }

    /**
     * @param int $line The 1-based line the library parsed.
     * @param int $row The row in its table; the header is row 1.
     * @param int $columns
     * @param int $prefix The bytes of the containers in front of the row.
     */
    public function add(int $line, int $row, int $columns, int $prefix): void
    {
        $this->rows[] = ['line' => $line, 'row' => $row, 'columns' => $columns, 'prefix' => $prefix];
    }

    /**
     * Turn the lines of the parsed body into lines of the input.
     *
     * @param int $lineBase The input lines before the parsed body (the frontmatter).
     * @param array<int>|null $bodyLines Per parsed line, its 1-based line in the body, where a fold joined lines.
     */
    public function locate(int $lineBase, ?array $bodyLines): void
    {
        foreach ($this->rows as &$row) {
            $row['line'] = $lineBase + ($bodyLines[$row['line'] - 1] ?? $row['line']);
        }
        unset($row);
    }

    /**
     * One loss per recorded row, read from `$input`, whose text the library may have seen rewritten.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(string $input): array
    {
        if ($this->rows === []) {
            return [];
        }
        $starts = (new InputLines())->starts($input);
        $out = [];
        foreach ($this->rows as ['line' => $line, 'row' => $row, 'columns' => $columns, 'prefix' => $prefix]) {
            $start = $starts[$line - 1];
            $text = rtrim(substr($input, $start, ($starts[$line] ?? strlen($input)) - $start), "\r\n");
            $from = $prefix + strspn($text, " \t", $prefix);
            $source = rtrim(substr($text, $from), " \t");
            $dropped = array_map(static fn (string $cell): string => trim($cell, " \t"), array_slice($this->cells($source), $columns));
            $out[] = new Diagnostic(
                new RecordCode('import-structure-repaired'),
                Severity::Warning,
                Channel::RenderLoss,
                'Table row ' . $row . ' has more cells than its header; dropped: ' . implode(' | ', $dropped),
                range: new ByteRange($start + $from, $start + $from + strlen($source)),
                foreignType: self::FOREIGN_TYPE,
                sourceLine: $line,
                fidelity: Fidelity::Dropped,
                confidence: Confidence::Exact,
            );
        }

        return $out;
    }

    /**
     * The cells `exceeds()` counts, with their escapes as written.
     *
     * @return array<string>
     */
    private function cells(string $row): array
    {
        $row = trim($row, self::SPACE);
        $row = str_starts_with($row, '|') ? substr($row, 1) : $row;
        $cells = preg_split('/(?<!\\\\)\|/', $row) ?: [];
        if (trim((string)end($cells), self::SPACE . "\f") === '') {
            array_pop($cells);
        }

        return $cells;
    }
}
