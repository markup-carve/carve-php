<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-rs 0.1.14 tests/a_continuation_cell_past_the_last_column_is_a_new_cell.rs,
 * lint_reports_the_row_on_the_plus_line (carve#7117), as carve-js lint/port-7117.test.mjs ports it.
 */
final class Port7117Test extends TestCase
{
    /**
     * @return void
     */
    public function testContinuationPastTheLastColumnReportsFromThePlusSign(): void
    {
        self::assertSame(
            [[10, 'This table row has 3 cells; the first row has 2. Add or remove a cell to match the table.']],
            self::found("| a | b |\n+ c | d | e |\n"),
        );
        self::assertSame([26], array_column(self::found("> | a | b |\n> | c | d |\n> + e | f | g |\n"), 0));
        self::assertSame([], self::found("| a | b |\n+ c | d |\n"));
        self::assertSame([[12, 21], [22, 31]], self::ranges("| a | b c |\n+ | | x |\n| d | e |\n"));
    }

    /**
     * @param string $source
     *
     * @return array<array{0: int, 1: string}>
     */
    private static function found(string $source): array
    {
        $out = [];
        foreach (Carve::lint($source) as $diagnostic) {
            if ($diagnostic->code->value === 'table-row-cell-count') {
                $out[] = [$diagnostic->range?->startOffset, $diagnostic->message];
            }
        }

        return $out;
    }

    /**
     * @param string $source
     *
     * @return array<array{0: int, 1: int}>
     */
    private static function ranges(string $source): array
    {
        $out = [];
        foreach (Carve::lint($source) as $diagnostic) {
            if ($diagnostic->code->value === 'table-row-cell-count') {
                $out[] = [$diagnostic->range?->startOffset, $diagnostic->range?->endOffset];
            }
        }

        return $out;
    }
}
