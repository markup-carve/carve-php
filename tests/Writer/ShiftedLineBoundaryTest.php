<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ShiftedLineBoundaryTest extends TestCase
{
    public function testQuoteIndentUsesTheBodyLineTabStop(): void
    {
        $csv = ">  ```csv{table}\n > \t\"one\n>  two\",y\n>  a,\"x\r\"\n>  ```\n";
        $layout = Carve::parseWithLayout($csv)->layout;
        $result = Carve::writeWithDiagnostics(Carve::parse(str_replace('a,', 'b,', $csv)), null, $layout);
        self::assertStringContainsString("b,\"x\r\"\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testTrailingBlankBeforeAnEmptySiblingIsInterior(): void
    {
        $text = new Paragraph(children: [new NonBreakingSpace(), new Text("\r "), new Text(''), new Text('more')]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$text]));
        self::assertSame("\\ \r more\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testShiftedTextStillOwnsItsValueLoss(): void
    {
        $result = Carve::formatWithDiagnostics("> \r\r\n>\n> z\r");
        self::assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame(
            ['/children/0/children/0/children/0/value', '/children/0/children/1/children/0/value'],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testEncodedSidecarIsSharedAcrossGroups(): void
    {
        $table = "{table}\n```csv\na,\"x\r\"\n```\n";
        $source = "\xFF\n\n" . str_repeat($table . "\n", 12);
        $layout = Carve::parseWithLayout($source)->layout;
        $result = Carve::writeWithDiagnostics(Carve::parse(str_replace('a,', 'b,', $source)), null, $layout);
        self::assertSame(12, substr_count($result->source, "b,\"x\r\"\n"));
        self::assertSame([], $result->diagnostics);
    }
}
