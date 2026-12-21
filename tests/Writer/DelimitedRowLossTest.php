<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\TableVerticalAlign;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedRowLossTest extends TestCase
{
    public function testAlreadyQuotedRowKeepsItsOwnRecord(): void
    {
        $source = "{table}\n```csv\n\"a,b\r\"\n\"x\r\"\ny\r \n```\n";
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testSuppliedTableReportsTheCellWithOrWithoutAnAlignmentLoss(): void
    {
        $parsed = Carve::parseWithLayout("{table}\n```csv\n\" x\r\"\n```\n");
        $path = str_repeat('/children/0', 6) . '/value';
        $plain = Carve::writeWithDiagnostics($parsed->tree);
        self::assertSame([$path], array_column($plain->diagnostics, 'path'));

        $table = $parsed->tree->children[0];
        self::assertInstanceOf(Table::class, $table);
        $column = new TableColumn(valign: TableVerticalAlign::Baseline);
        $tree = $parsed->tree->withChildren([$table->withColumns([$column])]);
        $result = Carve::writeWithDiagnostics($tree, null, $parsed->layout->withoutSource());
        self::assertSame([$path, '/children/0/columns/0/valign'], array_column($result->diagnostics, 'path'));
    }

    public function testOtherTextLossIsIndependentOfTheCarriageReturn(): void
    {
        $parsed = Carve::parseWithLayout("x\n\n- y\n");
        $list = $parsed->tree->children[1];
        $item = $list->children[0]->withChildren([new Paragraph(children: [new Text("a\nb")])]);
        $tree = $parsed->tree->withChildren([new Paragraph(children: [new Text("x\r")]), $list->withChildren([$item])]);
        $result = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
        self::assertSame(
            ['/children/0/children/0/value', '/children/1/children/0/children/0/children/0/value'],
            array_column($result->diagnostics, 'path'),
        );
    }
}
