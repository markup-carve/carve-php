<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DisplacedRecordTest extends TestCase
{
    public function testFootnoteLabelIsNotAQuoteMarker(): void
    {
        foreach (['[^a>b]: ', '[^α>β]: '] as $marker) {
            $lines = ['```csv{table}', '"one', 'two",y', "a,\"x\r\"", '```'];
            $source = $marker . implode("\n        ", $lines) . "\n";
            $layout = Carve::parseWithLayout($source)->layout;
            $tree = Carve::parse(str_replace('a,', 'b,', $source));
            $result = Carve::writeWithDiagnostics($tree, null, $layout);
            self::assertStringContainsString("b,\"x\r\"\n", $result->source);
            self::assertSame([], $result->diagnostics);
        }
    }

    public function testEmptyTextWithALanguageWritesAsWithoutIt(): void
    {
        $written = [];
        foreach ([null, 'en'] as $lang) {
            $text = new Paragraph(children: [new NonBreakingSpace(), new Text("\r"), new Text('', lang: $lang)]);
            $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$text]));
            $written[] = [$result->source, array_column($result->diagnostics, 'path')];
        }
        self::assertSame($written[0][0], $written[1][0]);
        self::assertSame([...$written[0][1], '/children/0/children/2/lang'], $written[1][1]);
    }

    public function testDisplacedMultilineParagraphKeepsItsOwnFieldLoss(): void
    {
        $result = Carve::formatWithDiagnostics("> \r\r\n>\n> z\r\r\n> more");
        self::assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame(
            ['/children/0/children/0/children/0/value', '/children/0/children/1/children/0/value'],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testDisplacedTableKeepsEachRowLoss(): void
    {
        $result = Carve::formatWithDiagnostics("> \r\r\n>\n> {table}\n> ```csv\n> x\r\r\n> y\r\r\n> ```\n");
        $cell = str_repeat('/children/0', 4) . '/value';
        self::assertSame(array_fill(0, 3, 'field-unspellable'), $result->codes());
        self::assertSame(
            [
                '/children/0/children/0/children/0/value',
                '/children/0/children/1/children/0' . $cell,
                '/children/0/children/1/children/1' . $cell,
            ],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testDisplacedEmptyLastFieldStillBelongsToTheCell(): void
    {
        $result = Carve::formatWithDiagnostics("> \r\r\n>\n> {table}\n> ```csv\n> a,\r\r\n> ```\n");
        self::assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame(
            '/children/0/children/1/children/0/children/0/children/1/children/0/children/0/value',
            $result->diagnostics[1]->path,
        );
    }

    public function testLostFirstItemDoesNotHideTheLaterField(): void
    {
        $result = Carve::formatWithDiagnostics("- \r\r\n-\n- z\r");
        self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame(
            ['/children/0/children/0/children/0/children/0', '/children/0/children/1/children/0/children/0/value'],
            array_column($result->diagnostics, 'path'),
        );
    }
}
