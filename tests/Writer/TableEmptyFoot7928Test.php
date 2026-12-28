<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: an empty foot is left out and reported, and a report of the columns stands only where the source lacks them.
 */
final class TableEmptyFoot7928Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function group(string $type, string ...$cells): array
    {
        $children = array_map(static fn (string $value): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $value]]]],
        ], $cells);

        return ['type' => $type, 'children' => $cells === [] ? [] : [['type' => 'table_row', 'children' => $children]]];
    }

    /**
     * @param array<array<string, mixed>> $groups
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function table(array $groups, array $fields = []): array
    {
        return $fields + [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => $groups,
        ];
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function tables(): iterable
    {
        $foot = self::group('table_foot');
        $live = self::group('table_body', '`', '`x`');
        $lost = 'structure-unspellable /children/0/children/1';

        yield 'a row that needs an escape (CC-9364)' => [[self::table([$live, $foot])], "| \\` | \\`x` |\n", [$lost]];
        yield 'the texts swapped (CC-9370)' => [
            [self::table([self::group('table_body', '`x`', '`'), $foot])],
            "| \\`x\\` | ` |\n",
            [$lost],
        ];

        yield 'plain texts' => [[self::table([self::group('table_body', 'a', 'b'), $foot])], "| a | b |\n", [$lost]];
        yield 'an alignment' => [
            [self::table([$live, $foot], ['columns' => [['type' => 'table_column', 'align' => 'right'], ['type' => 'table_column']]])],
            "{aligns=right}\n| \\` | \\`x` |\n",
            [$lost],
        ];

        yield 'a column that no row reaches' => [
            [self::table([$live, $foot], ['columns' => array_fill(0, 3, ['type' => 'table_column'])])],
            "| \\` | \\`x` |\n",
            ['field-unspellable /children/0/columns', $lost],
        ];

        yield 'two tables' => [
            [self::table([$live, $foot]), self::table([self::group('table_body', '`x`', '`'), $foot])],
            "| \\` | \\`x` |\n\n| \\`x\\` | ` |\n",
            [$lost, 'structure-unspellable /children/1/children/1'],
        ];

        yield 'a count in the attributes, which would take the row' => [
            [self::table([self::group('table_body', 'a', 'b'), $foot], ['attrs' => ['keyValues' => [['footer-rows', '1']]]])],
            "{footer-rows=0}\n| a | b |\n",
            ['field-unspellable /children/0/attrs', $lost],
        ];

        // The source joins the two feet, and no other report names that.
        $row = self::group('table_foot', '`', '`x`');

        yield 'two feet with rows' => [
            [self::table([$live, $row, $row])],
            "{footer-rows=2}\n| \\` | \\`x` |\n| \\` | \\`x` |\n| \\` | \\`x` |\n",
            ['field-unspellable /children/0/columns'],
        ];

        // The comment changes its group, and no other report names that.
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'c'];

        yield 'a foot with a comment alone' => [
            [self::table([$live, ['type' => 'table_foot', 'children' => [$comment]]])],
            "| \\` | \\`x` |\n%% c\n+ |\n",
            ['field-unspellable /children/0/columns'],
        ];

        yield 'a comment at the start of the second body' => [
            [self::table([$live, ['type' => 'table_body', 'children' => array_merge([$comment], (array)$live['children'])]])],
            "{body-rows=1,1}\n| \\` | \\`x` |\n%% c\n| \\` | \\`x` |\n",
            ['field-unspellable /children/0/columns'],
        ];
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('tables')]
    public function testAnEmptyFootHasNoKeyAndOneReport(array $blocks, string $source, array $losses): void
    {
        $result = (new Writer())->writeWithDiagnostics(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]);

        self::assertSame($source, $result->source);
        self::assertSame(
            $losses,
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }
}
