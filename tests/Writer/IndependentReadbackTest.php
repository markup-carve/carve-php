<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class IndependentReadbackTest extends TestCase
{
    public function testTerminalHardBreakKeepsTheCrInterior(): void
    {
        $line = new Line([new NonBreakingSpace(), new Text("\r"), new HardBreak()]);
        $tree = Carve::parse('x')->withChildren([new LineBlock([$line])]);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame("::: |\n\\ \r\\\n:::\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testUnrelatedInlineLossesSurviveTheTableCheck(): void
    {
        $csv = Carve::parseWithLayout("{table}\n```csv\n\"x\r\"\n```\n");
        $comment = new Comment(form: CommentForm::Line, value: 't');
        $paragraph = new Paragraph([new Text('a'), $comment, new Strong([new Text('z')])]);
        $tree = $csv->tree->withChildren([$csv->tree->children[0], $paragraph]);
        $result = Carve::writeWithDiagnostics($tree, null, $csv->layout->withoutSource());
        self::assertSame(['field-unspellable', 'field-unspellable', 'structure-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame('/children/1/children/1/value', $result->diagnostics[1]->path);
        self::assertSame('/children/1/children/2', $result->diagnostics[2]->path);
        self::assertSame('/children/1/children/2/children/0/value', $result->diagnostics[3]->path);
    }

    public function testAlignedTableAfterChangedBlockKeepsTheFieldLoss(): void
    {
        foreach (['=', '==', '==='] as $mark) {
            $source = "> {$mark} \r\r\n>\n> {table}\n> ```csv\n> x\r\r\n> ```\n";
            $result = Carve::formatWithDiagnostics($source);
            self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
            self::assertSame('/children/0/children/0', $result->diagnostics[0]->path);
            self::assertSame('/children/0/children/1' . str_repeat('/children/0', 5) . '/value', $result->diagnostics[1]->path);
        }
    }
}
