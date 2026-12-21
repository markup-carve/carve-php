<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedIndentTest extends TestCase
{
    public function testPhysicalPrefixBeforeOpenerAttributes(): void
    {
        foreach (['  ', '> ', '> > ', "\t"] as $prefix) {
            $lines = ['```csv{table}', '"one', 'two",y', "a,\"x\r\"", '```'];
            $source = $prefix . implode("\n" . $prefix, $lines) . "\n";
            $this->checkEdit($source, 'x');
        }
    }

    public function testQuoteProtectionUsesRepairedValue(): void
    {
        $this->checkEdit("{table}\n```csv\na,\"\0\r\"\n```\n", "\u{FFFD}");
    }

    private function checkEdit(string $source, string $value): void
    {
        $layout = Carve::parseWithLayout($source)->layout;
        $tree = Carve::parse(str_replace('a,', 'b,', $source));
        $result = Carve::writeWithDiagnostics($tree, null, $layout);
        self::assertStringContainsString("b,\"{$value}\r\"\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testTrailingEmptyRunLeavesTheLossOnTheText(): void
    {
        $text = new Paragraph(children: [new Text("x\r"), new Text(''), new Text('')]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$text]));
        self::assertSame(['/children/0/children/0/value'], array_column($result->diagnostics, 'path'));
        $space = new Paragraph(children: [new NonBreakingSpace(), new Text("\r"), new Text('')]);
        $result = Carve::writeWithDiagnostics(Carve::parse('x')->withChildren([$space]));
        self::assertSame("\u{00A0}\n", $result->source);
        self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
    }
}
