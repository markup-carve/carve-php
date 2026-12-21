<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\SuppliedLossPaths;
use PHPUnit\Framework\TestCase;

final class RecordLossPathTest extends TestCase
{
    public function testNestedRowAfterChangedHeading(): void
    {
        $result = Carve::formatWithDiagnostics("> = \r\r\n>\n> > {table}\n> > ```csv\n> > x\r\r\n> > ```\n");
        self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame('/children/0/children/1' . str_repeat('/children/0', 6) . '/value', $result->diagnostics[1]->path);
    }

    public function testCellBreakBecomesASpaceAfterAnEmptyText(): void
    {
        $text = new CellParagraph([new Text("a\r"), new Text(''), new SoftBreak(), new Text('b')]);
        $row = new TableRow(children: [new TableCell(header: false, children: [$text])]);
        $table = new Table(columns: [new TableColumn()], children: [new TableBody(children: [$row])]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$table]));
        self::assertSame("| a\r b |\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
    }

    public function testTrimmedIndexUsesTheOriginalParentAndConsecutiveGaps(): void
    {
        $paths = new SuppliedLossPaths(['/children' => [4, 2, 1], '/children/3/children' => [6, 3, 0]]);
        self::assertSame('/children/3/children/4', $paths->of('/children/1/children/2'));
        self::assertSame('/children/5', $paths->of('/children/2'));
        self::assertSame('/children/3/children/7', $paths->of('/children/1/children/4'));
    }
}
