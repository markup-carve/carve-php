<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: the cost of a table with losses grows with the document, not with its rows times its definitions.
 */
final class TableRepairCost7914Test extends TestCase
{
    /**
     * Rows with `$first` and the text `$literal`, and link definitions `ref0` and so on.
     *
     * @param int $rows
     * @param int $definitions
     * @param array<array<string, mixed>> $first
     * @param string $literal
     *
     * @return array<string, mixed>
     */
    private static function document(int $rows, int $definitions, array $first, string $literal): array
    {
        $cell = static fn (array $nodes): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => $nodes],
            ],
        ];
        $row = ['type' => 'table_row', 'children' => [$cell($first), $cell([['type' => 'text', 'value' => $literal]])]];
        $blocks = [];
        for ($at = 0; $at < $definitions; $at++) {
            $blocks[] = [
                'type' => 'link_reference_definition',
                'namespace' => 'link',
                'key' => "ref$at",
                'href' => "/url/$at",
            ];
        }
        $table = [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => [
                ['type' => 'table_body', 'children' => array_fill(0, $rows, $row)],
            ],
        ];

        return ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table, ...$blocks]];
    }

    public function testRowsWithALossDoNotWriteEveryDefinition(): void
    {
        $link = ['type' => 'link', 'href' => 'a`b', 'children' => [['type' => 'text', 'value' => 'x']]];
        $write = static fn (int $rows, int $definitions): Closure => static fn () => (new Writer())->writeWithDiagnostics(
            self::document($rows, $definitions, [$link], '`c` ^[n]'),
        );
        [$rows, $definitions, $both] = [$write(16, 0), $write(1, 160), $write(16, 160)];

        $excess = Linearity::excess(static fn () => [$rows(), $definitions()], $both, 1, 1, 3, 2.0);

        // A write of all definitions with each row reads about 4 here.
        $this->assertLessThanOrEqual(2.0, $excess);
    }

    public function testARowWithALossKeepsTheEscapeThatADefinitionAsksFor(): void
    {
        $broken = [['type' => 'text', 'value' => 'p'], ['type' => 'soft_break'], ['type' => 'text', 'value' => 'q']];
        $written = (new Writer())->writeWithDiagnostics(self::document(2, 2, $broken, '[ref1]'));

        $this->assertSame(2, substr_count($written->source, '| \[ref1] |'));
        $this->assertSame(
            ['structure-unspellable'],
            array_values(array_unique(array_map(static fn (Diagnostic $entry): string => $entry->code->value, $written->diagnostics))),
        );
    }
}
