<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Preservation;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Preservation\TableFinding;
use MarkupCarve\Carve\Preservation\TableTarget;
use PHPUnit\Framework\TestCase;

/**
 * carve#7707: C2-B-213 gives a column the mark of the last head cell that starts in it. Every head row, an empty one
 * too, uses up one row of a span above, and in a table with span marks a derived count reserves no slot (C2-B-174).
 */
final class HeadMarksRowSpanTest extends TestCase
{
    public function testEmptyRowUsesUpTheRowASpanCovers(): void
    {
        $tree = self::tree(
            [[self::th('H', ['rowspan' => 2]), self::th('I')], [], [self::th('J', ['align' => 'right']), self::th('K')]],
            [[self::td('x'), self::td('y')]],
        );
        $this->assertSame(implode("\n", [
            '<table>',
            '  <thead>',
            '    <tr><th rowspan="2" scope="col" style="text-align: right;">H</th><th scope="col">I</th></tr>',
            '    <tr></tr>',
            '    <tr><th scope="col" style="text-align: right;">J</th><th scope="col">K</th></tr>',
            '  </thead>',
            '  <tbody>',
            '    <tr><td style="text-align: right;">x</td><td>y</td></tr>',
            '  </tbody>',
            '</table>',
        ]), rtrim(Carve::render($tree), "\n"));
        $this->assertSame(['/children/0/columns/0'], self::alignedColumns($tree));
    }

    public function testSpanRightOfTheLastCellOfARowIsUsedUp(): void
    {
        $tree = self::tree(
            [[self::th('A'), self::th('B', ['rowspan' => 2])], [self::th('C')], [self::th('D'), self::th('E', ['align' => 'center'])]],
            [[self::td('x'), self::td('y')]],
        );
        $this->assertSame('<tr><td>x</td><td style="text-align: center;">y</td></tr>', self::bodyRow(Carve::render($tree)));
        $this->assertSame(['/children/0/columns/1'], self::alignedColumns($tree));
    }

    public function testTwoEmptyRowsUnderASpanOfThree(): void
    {
        $tree = self::tree(
            [[self::th('H', ['rowspan' => 3]), self::th('I')], [], [], [self::th('J', ['align' => 'left']), self::th('K')]],
            [[self::td('x'), self::td('y')]],
        );
        $this->assertSame('<tr><td style="text-align: left;">x</td><td>y</td></tr>', self::bodyRow(Carve::render($tree)));
    }

    public function testRowTheSpanStillCoversPlacesItsCellRightOfIt(): void
    {
        $tree = self::tree(
            [[self::th('H', ['rowspan' => 2]), self::th('I')], [self::th('J', ['align' => 'right'])]],
            [[self::td('x'), self::td('y')]],
        );
        $this->assertSame('<tr><td>x</td><td style="text-align: right;">y</td></tr>', self::bodyRow(Carve::render($tree)));
        $this->assertSame(['/children/0/columns/1'], self::alignedColumns($tree));
    }

    public function testCaretRowInTheHeadReservesNoSlot(): void
    {
        $tree = Carve::parse("|= a |= b |\n|= ^ |= c |\n|={>} d |= e |\n| x | y |\n");
        $html = Carve::render($tree);
        $this->assertStringContainsString('<tr><th scope="col" style="text-align: right;">d</th><th scope="col">e</th></tr>', $html);
        $this->assertSame('<tr><td style="text-align: right;">x</td><td>y</td></tr>', self::bodyRow($html));
        $this->assertSame(['/children/0/columns/0'], self::alignedColumns($tree));
    }

    /**
     * @param array<array<array<string, mixed>>> $head
     * @param array<array<array<string, mixed>>> $body
     * @param int $width
     */
    private static function tree(array $head, array $body, int $width = 2): Document
    {
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells];

        return Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0', 'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, $width, ['type' => 'table_column']),
                    'children' => [
                        ['type' => 'table_head', 'children' => array_map($row, $head)],
                        ['type' => 'table_body', 'children' => array_map($row, $body)],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $text
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function th(string $text, array $fields = []): array
    {
        return [
            'type' => 'table_cell',
            'header' => true,
            ...$fields,
            'children' => [['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $text]]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function td(string $text): array
    {
        return self::th($text, ['header' => false]);
    }

    private static function bodyRow(string $html): ?string
    {
        return preg_match('~<tbody>\n\s*(<tr>.*</tr>)~u', $html, $m) === 1 ? $m[1] : null;
    }

    /**
     * @return array<string>
     */
    private static function alignedColumns(Document $tree): array
    {
        $paths = array_map(
            static fn (TableFinding $f): string => $f->path,
            array_filter(
                Carve::assessTablePreservation($tree, TableTarget::Plain)->diagnostics,
                static fn (TableFinding $f): bool => $f->field->value === 'cell-alignment' && str_contains($f->path, '/columns/'),
            ),
        );

        return array_values($paths);
    }

    public function testOnlyAHeaderCellInTheHeadAlignsItsColumn(): void
    {
        $tree = static fn (string $row): Document => Carve::parse("{header-rows=2}\n|={>v} Price |\n" . $row . "\n| 42 |\n");

        $data = $tree('|{<^} USD |');
        $this->assertSame('<tr><td style="text-align: right; vertical-align: bottom;">42</td></tr>', self::bodyRow(Carve::render($data)));
        $this->assertStringContainsString('"resolvedAlign":"right","resolvedValign":"bottom"', Carve::encodeTree($data));
        $header = Carve::render($tree('|={<^} USD |'));
        $this->assertSame('<tr><td style="text-align: left; vertical-align: top;">42</td></tr>', self::bodyRow($header));
    }
}
