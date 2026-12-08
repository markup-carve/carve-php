<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Test\Support\MigrationArrays;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6176: a migrated 0.1 cell keeps its positions, and a cell whose text starts or ends with a tab has no pipe
 * spelling (C2-B-171), so the table is written delimited (C2-W-066). 0.1 corpus row
 * 589-an-explicitly-delimited-row-of-blank-cells-is-a-table-22.
 */
final class MigratedCellTab6176Test extends TestCase
{
    /**
     * @return array<string, array{array<string>, string}>
     */
    public static function cellsProvider(): array
    {
        return [
            'a lone tab' => [["\t"], "{table header-rows=0}\n```csv\n\t\n```\n"],
            'trailing tabs' => [["a\t", "b\t"], "{table header-rows=0}\n```csv\na\t,b\t\n```\n"],
        ];
    }

    /**
     * @param array<string> $values
     * @param string $expected
     */
    #[DataProvider('cellsProvider')]
    public function testTabCellReadsBack(array $values, string $expected): void
    {
        $cells = [];
        $offset = 1;
        foreach ($values as $value) {
            $pos = [
                'startLine' => 1,
                'endLine' => 1,
                'startColumn' => $offset + 1,
                'endColumn' => $offset + 1 + strlen($value),
                'startOffset' => $offset,
                'endOffset' => $offset + strlen($value),
            ];
            $cells[] = [
                'type' => 'table_cell',
                'header' => false,
                'children' => [['type' => 'text', 'value' => $value, 'pos' => $pos]],
                'pos' => $pos,
            ];
            $offset += strlen($value) + 1;
        }
        $old = ['type' => 'document', 'children' => [['type' => 'table', 'rows' => [['type' => 'table_row', 'cells' => $cells]]]]];

        $document = MigrationArrays::of(Opts::json($old))->document;
        self::assertIsArray($document);
        $written = Carve::write(Opts::doc($document));

        self::assertSame($expected, $written);
        self::assertSame(
            '<td>' . implode('</td><td>', $values) . '</td>',
            preg_replace('/\s*<(\/?)(table|tbody|tr)>\s*/', '', Carve::render($written)),
        );
    }
}
