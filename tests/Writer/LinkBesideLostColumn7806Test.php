<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a cell that takes in the next one loses only its own field, and the next cell and its column are gone.
 */
final class LinkBesideLostColumn7806Test extends TestCase
{
    /**
     * @param list<list<array<string, mixed>>> $cells
     * @param string $written
     * @param list<string> $losses
     */
    #[DataProvider('rows')]
    public function testTheLostCellAndItsColumnAreNamed(array $cells, string $written, array $losses): void
    {
        $row = array_map(static fn (array $content): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [['type' => 'cell_paragraph', 'children' => $content]],
        ], $cells);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, count($cells), ['type' => 'table_column']),
                    'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => $row]]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        $this->assertSame($written, $result->source);
        $this->assertSame($losses, array_map(
            static fn ($entry): string => $entry->code->value . ' ' . $entry->path,
            $result->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{list<list<array<string, mixed>>>, string, list<string>}>
     */
    public static function rows(): iterable
    {
        $columns = 'field-unspellable /children/0/columns';
        $row = '/children/0/children/0/children/0/children';
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $link = static fn (array $content): array => [
            'type' => 'link',
            'href' => 'a`b',
            'dir' => 'rtl',
            'children' => $content,
        ];
        $code = ['type' => 'code', 'value' => 'z'];

        yield 'an empty link' => [
            [[$link([])], [$code]],
            "| [](a`b) | `z` |\n",
            [$columns, "field-unspellable {$row}/0/children/0/children/0/dir", "structure-unspellable {$row}/1"],
        ];

        yield 'a link with a text' => [
            [[$link([$text('q')])], [$code]],
            "| [q](a`b) | `z` |\n",
            [$columns, "field-unspellable {$row}/0/children/0/children/0/dir", "structure-unspellable {$row}/1"],
        ];

        yield 'a text with the closing backtick' => [
            [[$link([])], [$text('c`')]],
            "| [](a`b) | c` |\n",
            [$columns, "field-unspellable {$row}/0/children/0/children/0/dir", "structure-unspellable {$row}/1"],
        ];

        yield 'behind another cell' => [
            [[$text('w')], [$link([])], [$code]],
            "| w | [](a`b) | `z` |\n",
            [$columns, "field-unspellable {$row}/1/children/0/children/0/dir", "structure-unspellable {$row}/2"],
        ];

        yield 'two links that each take in a cell' => [
            [[$link([])], [$text('c`')], [$link([])], [$text('c`')]],
            "| [](a`b) | c` | [](a`b) | c` |\n",
            [
                $columns,
                "field-unspellable {$row}/0/children/0/children/0/dir",
                "structure-unspellable {$row}/1",
                "field-unspellable {$row}/2/children/0/children/0/dir",
                "structure-unspellable {$row}/3",
            ],
        ];

        yield 'a text in front of the second link stands' => [
            [[$link([])], [$text('c`')], [$text('some'), $link([])], [$text('c`')]],
            "| [](a`b) | c` | some[](a`b) | c` |\n",
            [
                $columns,
                "field-unspellable {$row}/0/children/0/children/0/dir",
                "structure-unspellable {$row}/1",
                "field-unspellable {$row}/2/children/0/children/1/dir",
                "structure-unspellable {$row}/3",
            ],
        ];

        yield 'a last cell that starts like a lost one' => [
            [[$link([])], [$text('X')], [$text('Y')], [$text('c`')], [$text('Yabc')]],
            "| [](a`b) | X | Y | c` | Yabc |\n",
            [
                $columns,
                "field-unspellable {$row}/0/children/0/children/0/dir",
                "structure-unspellable {$row}/1",
                "structure-unspellable {$row}/2",
                "structure-unspellable {$row}/3",
            ],
        ];
    }
}
