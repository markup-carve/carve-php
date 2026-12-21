<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class LineEndSiblingTest extends TestCase
{
    public function testListAttributesDoNotOpenQuotes(): void
    {
        foreach (['-{k=">"} ', '*{k=">"} ', '1.{k=">"} ', '1){k=">"} ', '-{k="α>"} ', '-{k=">"} [x] '] as $marker) {
            $lines = ['```csv{table}', '"one', 'two",y', "a,\"x\r\"", '```'];
            $source = $marker . implode("\n" . str_repeat(' ', mb_strlen($marker)), $lines) . "\n";
            $layout = Carve::parseWithLayout($source)->layout;
            $tree = Carve::parse(str_replace('a,', 'b,', $source));
            $result = Carve::writeWithDiagnostics($tree, null, $layout);
            self::assertStringContainsString("b,\"x\r\"\n", $result->source);
            self::assertSame([], $result->diagnostics);
        }
    }

    public function testSuppliedBackslashBeforeCrAndSoftBreak(): void
    {
        $text = new Paragraph(children: [new Text("x\\\r"), new SoftBreak(), new Text('y')]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$text]));
        self::assertSame("x\\\\\r\ny\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testLastMatchedParagraphIsNotMissing(): void
    {
        foreach (['', "> a\n>\n", "> \r\r\n>\n"] as $middle) {
            $source = "> \r\r\n>\n" . $middle . '> !hello';
            $result = Carve::formatWithDiagnostics($source);
            self::assertStringEndsWith("> !hello\n", $result->source);
        }
    }

    public function testTableCaptionRetainsBothImageWarnings(): void
    {
        $parsed = Carve::parseWithLayout("{table}\n```csv\n\"x\r\"\n```\n");
        $table = $parsed->tree->children[0];
        self::assertInstanceOf(Table::class, $table);
        $caption = new Caption([new Paragraph(children: [new Image()])]);
        $tree = $parsed->tree->withChildren([$table->withCaption($caption)]);
        $result = Carve::writeWithDiagnostics($tree, null, $parsed->layout->withoutSource());
        self::assertSame(['field-unspellable', 'image-alt-unknown', 'image-src-unknown'], $result->codes());
        self::assertSame('/children/0/caption/children/0/children/0', $result->diagnostics[1]->path);
        self::assertSame($result->diagnostics[1]->path, $result->diagnostics[2]->path);
    }
}
