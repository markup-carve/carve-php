<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedContainerTest extends TestCase
{
    public function testNestedMultilineRecordAndBackticksInAttributes(): void
    {
        foreach (['', '> ', '> > '] as $prefix) {
            $lines = ['{table k="```"}', '```csv', '"one', 'two",y', "a,\"x\r\"", '```'];
            $source = $prefix . implode("\n" . $prefix, $lines) . "\n";
            $layout = Carve::parseWithLayout($source)->layout;
            $tree = Carve::parse(str_replace('a,', 'b,', $source));
            $result = Carve::writeWithDiagnostics($tree, null, $layout);
            self::assertStringContainsString("b,\"x\r\"\n", $result->source);
            self::assertSame([], $result->diagnostics);
        }
    }

    public function testSoftBreakFlattenedInAPipeCellDoesNotConsumeCr(): void
    {
        $text = new CellParagraph([new NonBreakingSpace(), new Text("\r"), new SoftBreak(), new Text('more')]);
        $tree = Carve::parse('x')->withChildren([$this->table($text)]);
        self::assertSame("| \\ \r more |\n", Carve::writeWithDiagnostics($tree)->source);
    }

    public function testSeparateTableRetainsItsOwnReadbackLosses(): void
    {
        $csv = Carve::parseWithLayout("{table}\n```csv\n\"x\r\"\n```\n");
        $comment = new Comment(form: CommentForm::Line, value: 't ');
        $cell = new CellParagraph([$comment, new Strong([new Text('s')])]);
        $tree = $csv->tree->withChildren([$csv->tree->children[0], $this->table($cell)]);
        $result = Carve::writeWithDiagnostics($tree, null, $csv->layout->withoutSource());
        self::assertSame(['field-unspellable', 'field-unspellable', 'structure-unspellable', 'field-unspellable'], $result->codes());
    }

    private function table(CellParagraph $paragraph): Table
    {
        $cell = new TableCell(header: false, children: [$paragraph]);
        $row = new TableRow(children: [$cell]);

        return new Table(columns: [new TableColumn()], children: [new TableBody(children: [$row])]);
    }
}
