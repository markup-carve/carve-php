<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedRecoveryTest extends TestCase
{
    public function testKeepCanonicalCloserAndOtherRowContents(): void
    {
        foreach (['csv', 'tsv'] as $format) {
            $open = "{table}\n```{$format}\n";
            $body = "\"x\r\"\ny\r \n";
            self::assertSame($open . $body . "```\n", Carve::format($open . $body . '```'));
            $long = "{table}\n````{$format}\n";
            self::assertSame($open . "\"x\r\"\ny\n```\n", Carve::format($long . "\"x\r\"\ny"));
        }
    }

    public function testSourceLessSidecarReportsBothCellValues(): void
    {
        $parsed = Carve::parseWithLayout("{table}\n```csv\n\"x\r\"\n\"y\r\"\n```\n");
        $result = Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout->withoutSource());
        $suffix = str_repeat('/children/0', 4) . '/value';
        self::assertSame(
            ['/children/0/children/0' . $suffix, '/children/0/children/1' . $suffix],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testSuppliedSiblingsRetainTheirOwnWarnings(): void
    {
        $table = "{table}\n```csv\n\"x\r\"\n```\n";
        $parsed = Carve::parseWithLayout("![](x)\n\n" . $table);
        $paragraph = $parsed->tree->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $image = new Paragraph(children: [new Image()], role: $paragraph->role);
        $text = new Paragraph(children: [new Text('y ')]);
        foreach ([$image, $text] as $block) {
            $tree = new Document(children: [$block, $parsed->tree->children[1]], astVersion: $parsed->tree->astVersion);
            $result = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
            self::assertSame($block === $image ? ['image-alt-unknown', 'image-src-unknown'] : [], $result->codes());
            self::assertStringEndsWith($table, $result->source);
        }
    }

    public function testShiftedParagraphSurvives(): void
    {
        $result = Carve::formatWithDiagnostics("> \r\r\n>\n> z");
        self::assertSame(['/children/0/children/0/children/0/value'], array_column($result->diagnostics, 'path'));
    }
}
