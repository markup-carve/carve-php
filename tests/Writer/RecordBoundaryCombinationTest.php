<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class RecordBoundaryCombinationTest extends TestCase
{
    public function testEditedFieldDoesNotInheritTheQuotesOfASuffix(): void
    {
        $layout = Carve::parseWithLayout("{table}\n```csv\n\"prefix\"\"x\r\"\n```\n")->layout;
        $tree = Carve::parse("{table}\n```csv\n\"x\r\"\n```\n");
        $result = Carve::writeWithDiagnostics($tree, null, $layout);
        self::assertSame("{table}\n```csv\nx\r\n```\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testNestedBreakDoesNotEndTheLeaf(): void
    {
        $parsed = Carve::parse("::: \\\nx\n:::\n");
        $paragraph = new Paragraph([new Strong([new Text("x\r"), new HardBreak()])]);
        $tree = $parsed->withChildren([$parsed->children[0]->withChildren([$paragraph])]);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame([str_repeat('/children/0', 4) . '/value'], array_column($result->diagnostics, 'path'));
    }

    public function testChangedHeadingAndMissingParagraphDoNotMaskTheTable(): void
    {
        foreach ([1 => '', 2 => "> \r\r\n>\n"] as $index => $before) {
            $source = "> = \r\r\n>\n" . $before . "> {table}\n> ```csv\n> x\r\r\n> ```\n>\n> \r";
            $result = Carve::formatWithDiagnostics($source);
            $cell = '/children/0/children/' . $index . str_repeat('/children/0', 5);
            self::assertSame($cell . '/value', $result->diagnostics[$index]->path);
            self::assertSame('field-unspellable', $result->diagnostics[$index]->code->value);
        }
    }
}
