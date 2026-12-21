<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TrimmedRowAndSpaceTest extends TestCase
{
    public function testLossInAnotherRecordDoesNotRemoveProtection(): void
    {
        $open = "{table}\n```csv\n\"x\r\"\ny";
        $result = Carve::formatWithDiagnostics($open . "\r\r\n```\n");
        self::assertSame($open . "\r\n```\n", $result->source);
        $path = '/children/0/children/1' . str_repeat('/children/0', 4) . '/value';
        self::assertSame([$path], array_column($result->diagnostics, 'path'));
    }

    public function testSidecarPreservesOnlyTheFinalCell(): void
    {
        $csv = "{table}\n```csv\n\"one\ntwo\",y\na,\"x\r\"\n```\n";
        $edit = str_replace('a,', 'b,', $csv);
        $layout = Carve::parseWithLayout($csv)->layout;
        $result = Carve::writeWithDiagnostics(Carve::parse($edit), null, $layout);
        self::assertSame($edit, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testBlankBeforeBreakIsCountedInTheSuppliedPath(): void
    {
        $parsed = Carve::parseWithLayout("{table}\n```csv\nx\n```\n^ cap\n");
        $table = $parsed->tree->children[0];
        self::assertInstanceOf(Table::class, $table);
        $text = new Paragraph(children: [new Text('a'), new Text(' '), new SoftBreak(), new Text("b\r")]);
        $tree = $parsed->tree->withChildren([$table->withCaption(new Caption([$text]))]);
        $result = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
        self::assertSame(['/children/0/caption/children/0/children/3/value'], array_column($result->diagnostics, 'path'));
    }

    public function testTrimmedCarriageReturnExposesSpaceAtEnd(): void
    {
        $paragraph = new Paragraph(children: [new NonBreakingSpace(), new Text("\r \t")]);
        $tree = Carve::parse('x')->withChildren([$paragraph]);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame("\u{00A0}\n", $result->source);
        self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
    }
}
