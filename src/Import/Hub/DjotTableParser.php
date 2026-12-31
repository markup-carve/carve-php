<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Block\TableParser;

/**
 * The table rows of djot.js. It has no attributes behind a row or before a cell, no spans and no `+` continuation
 * rows, and a row in which a cell does not end is text.
 *
 * @internal
 */
final class DjotTableParser extends TableParser
{
    /**
     * The suffix of a line that opens the body of a definition, see `DjotAttributeLines::blockMark()`.
     */
    public string $blockMark = "\t";

    private string $row = '';

    /**
     * @var array<string>|null The cells of the row read last, null when it is no row.
     */
    private ?array $cells = null;

    public function isTableRow(string $line): bool
    {
        // The library asks this to tell a block that opens the body of a definition from its term.
        return str_ends_with($line, $this->blockMark) || $this->cells($line) !== null;
    }

    public function stripRowAttributes(string $line): string
    {
        return $line;
    }

    /**
     * @param string $line
     *
     * @return array<string, string>
     */
    public function extractRowAttributes(string $line): array
    {
        return [];
    }

    public function isSeparatorRow(string $line): bool
    {
        return preg_match('/\A\|(?::?-++:?[ \t]*+\|[ \t]*+)++\z/', $line) === 1;
    }

    /**
     * @param string $line
     *
     * @return array<string>
     */
    public function parseTableCells(string $line): array
    {
        return $this->cells($line) ?? [];
    }

    /**
     * @param string $line
     *
     * @return array<array{content: string, attributes: array<string, string>}>
     */
    public function parseTableCellsWithAttributes(string $line): array
    {
        return array_map(
            static fn (string $cell): array => ['content' => $cell, 'attributes' => []],
            $this->parseTableCells($line),
        );
    }

    public function isPotentialTableRowWithUnclosedCodeSpan(string $line): bool
    {
        return false;
    }

    public function isRowspanMarker(string $cellContent): bool
    {
        return false;
    }

    public function isColspanMarker(string $cellContent): bool
    {
        return false;
    }

    public function isContinuationRow(string $line): bool
    {
        return false;
    }

    /**
     * @return array<string>|null
     */
    private function cells(string $line): ?array
    {
        if ($line !== $this->row) {
            $this->row = $line;
            $this->cells = $this->split(rtrim($line, " \t\r\0"));
        }

        return $this->cells;
    }

    /**
     * @return array<string>|null
     */
    private function split(string $row): ?array
    {
        $length = strlen($row);
        if ($length < 2 || $row[0] !== '|' || $row[$length - 1] !== '|') {
            return null;
        }
        $cells = [];
        for ($from = 1; $from < $length; $from = $end + 1) {
            $end = $this->cellEnd($row, $from);
            if ($end === null) {
                return null;
            }
            $cells[] = substr($row, $from, $end - $from);
        }

        return $cells;
    }

    /**
     * The `|` that ends the cell: the first one outside a code span and not behind a backslash. An attribute group
     * hides backticks only.
     */
    private function cellEnd(string $row, int $at): ?int
    {
        $length = strlen($row);
        $textEnd = 0;
        while (($at += strcspn($row, '|`{\\', $at)) < $length) {
            $char = $row[$at];
            if ($char === '|') {
                return $at;
            }
            if ($char === '`') {
                $at = $this->codeEnd($row, $at);
            } elseif ($char === '\\') {
                $at += $this->escapeWidth($row, $at);
            } elseif ($at < $textEnd || DjotDelimiter::tryFrom($row[$at + 1] ?? '') !== null) {
                $at++;
            } else {
                $group = DjotAttributeGroup::read($row, $at);
                $pipe = $this->groupPipe($row, $at, $group->position);
                if ($pipe !== null) {
                    return $pipe;
                }
                $textEnd = $group->closed ? $textEnd : $group->position;
                $at = $group->closed ? $group->position + 1 : $at + 1;
            }
        }

        return null;
    }

    /**
     * A `|` behind any backslash stays in the cell, one that is itself escaped included.
     */
    private function escapeWidth(string $row, int $at): int
    {
        return ctype_punct($row[$at + 1] ?? '') ? 2 + (substr($row, $at, 3) === '\\\\|' ? 1 : 0) : 1;
    }

    private function codeEnd(string $row, int $at): int
    {
        $fence = strspn($row, '`', $at);
        $at += $fence;
        $length = strlen($row);
        while (($at += strcspn($row, '`', $at)) < $length) {
            $width = strspn($row, '`', $at);
            $at += $width;
            if ($width === $fence) {
                return $at;
            }
        }

        return $at;
    }

    private function groupPipe(string $row, int $at, int $end): ?int
    {
        $pipe = strpos($row, '|', $at);
        while ($pipe !== false && $pipe <= $end) {
            if ($row[$pipe - 1] !== '\\') {
                return $pipe;
            }
            $pipe = strpos($row, '|', $pipe + 1);
        }

        return null;
    }
}
