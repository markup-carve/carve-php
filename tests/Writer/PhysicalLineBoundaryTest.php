<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class PhysicalLineBoundaryTest extends TestCase
{
    public function testMultilineRecordMayHaveLessIndentThanTheOpener(): void
    {
        $csv = "{table}\n  ```csv\n \"one\n two\",y\n  a,\"x\r\"\n  ```\n";
        $layout = Carve::parseWithLayout($csv)->layout;
        $result = Carve::writeWithDiagnostics(Carve::parse(str_replace('a,', 'b,', $csv)), null, $layout);
        self::assertSame("{table}\n```csv\n\"one\ntwo\",y\nb,\"x\r\"\n```\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testBareRunIsMeasuredOnTheValueAndTheReadbackReportsLostColumns(): void
    {
        $csv = "{table}\n````csv\n\"one\n```\r\r\ntwo\",y\na,b\n````\n";
        $layout = Carve::parseWithLayout($csv)->layout;
        $result = Carve::writeWithDiagnostics(Carve::parse(str_replace('a,', 'b,', $csv)), null, $layout);
        self::assertSame("{table}\n```csv\n\"one\n```\r\ntwo\",y\nb,b\n\\```\n", $result->source);
        self::assertSame('/children/0/columns', $result->diagnostics[0]->path);
        self::assertSame(
            ['field-unspellable', 'structure-unspellable', 'structure-unspellable', 'structure-unspellable'],
            $result->codes(),
        );
    }

    public function testEmptyTextBeforeAWordIsNotTheEndOfTheLine(): void
    {
        $text = new Paragraph(children: [new NonBreakingSpace(), new Text("\r"), new Text(''), new Text('more')]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$text]));
        self::assertSame("\\ \rmore\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
