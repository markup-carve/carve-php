<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-172: a `^` in the first column of a wider cell joins it when the `<` marks behind it cover exactly the other
 * columns.
 */
final class WideRowSpanTest extends TestCase
{
    public function testJoinedMarksKeepTheirPositions(): void
    {
        $table = Carve::parse("| a | < | b |\n| ^ | < | c |\n")->children[0];
        $this->assertInstanceOf(Table::class, $table);
        $body = $table->children[0];
        $this->assertInstanceOf(TableBody::class, $body);
        $found = [];
        foreach ($body->children as $row) {
            $this->assertInstanceOf(TableRow::class, $row);
            foreach ($row->children as $cell) {
                $this->assertInstanceOf(TableCell::class, $cell);
                $pos = $cell->pos;
                $this->assertNotNull($pos);
                $found[] = [$cell->span?->value, $cell->rowspan, $cell->colspan, $pos->startLine, $pos->startColumn, $pos->endColumn];
            }
        }
        $this->assertSame([
            [null, 2, 2, 1, 2, 5],
            ['colspan', null, null, 1, 6, 9],
            [null, null, null, 1, 10, 13],
            ['rowspan', null, null, 2, 2, 5],
            ['colspan', null, null, 2, 6, 9],
            [null, null, null, 2, 10, 13],
        ], $found);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function shapes(): array
    {
        $head = '<tr><td colspan="2">North</td><td>1</td></tr>';

        return [
            'a cell inside the run' => ['| ^ | b | 2 |', $head . '<tr><td>^</td><td>b</td><td>2</td></tr>'],
            'two row marks' => ['| ^ | ^ | 2 |', $head . '<tr><td>^</td><td>^</td><td>2</td></tr>'],
            'a longer run' => ['| ^ | < | < |', $head . '<tr><td colspan="3">^</td></tr>'],
            'a shorter row' => ['| ^ |', $head . '<tr><td>^</td></tr>'],
        ];
    }

    #[DataProvider('shapes')]
    public function testOtherShapesStayText(string $row, string $expected): void
    {
        $html = Carve::render("| North | < | 1 |\n" . $row . "\n");
        $this->assertStringContainsString($expected, (string)preg_replace('~\n *~', '', $html));
    }

    public function testManyMarkedRowsStayLinear(): void
    {
        $work = static function (int $rows): callable {
            $source = "| a | < | b |\n" . str_repeat("| ^ | < | c |\n", $rows);

            return static fn (): string => Carve::write(Carve::parse($source)) . Carve::render($source);
        };
        $this->assertLessThan(Linearity::LIMIT, Linearity::excess($work(250)(...), $work(2000)(...), 8));
    }
}
