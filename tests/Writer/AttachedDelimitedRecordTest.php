<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class AttachedDelimitedRecordTest extends TestCase
{
    public function testVirtualMarkerIndentationUsesLogicalRecords(): void
    {
        foreach (['csv' => ',', 'tsv' => "\t"] as $format => $separator) {
            $lines = ["```{$format}{table}", '"one', 'two"' . $separator . 'y', 'a' . $separator . "\"x\r\"", '```'];
            $source = "- [ ] +\n" . implode("\n    ", $lines) . "\n";
            $layout = Carve::parseWithLayout($source)->layout;
            $tree = Carve::parse(str_replace('a' . $separator, 'b' . $separator, $source));
            $result = Carve::writeWithDiagnostics($tree, null, $layout);
            self::assertStringContainsString('b' . $separator . "\"x\r\"\n", $result->source);
            self::assertSame([], $result->diagnostics);
        }
    }

    public function testReadbackLossInAnotherTableNeedsNoLocalWarning(): void
    {
        $csv = Carve::parseWithLayout("{table}\n```csv\n\"x\r\"\n```\n");
        $comment = new Comment(form: CommentForm::Line, value: 't');
        $paragraph = new CellParagraph([$comment, new Strong([new Text('s')])]);
        $row = new TableRow(children: [new TableCell(header: false, children: [$paragraph])]);
        $table = new Table(columns: [new TableColumn()], children: [new TableBody(children: [$row])]);
        $tree = $csv->tree->withChildren([$csv->tree->children[0], $table]);
        $result = Carve::writeWithDiagnostics($tree, null, $csv->layout->withoutSource());
        // C2-W-117: the last entry is the text of the lost strong, which the comment took in.
        self::assertSame(
            ['field-unspellable', 'field-unspellable', 'structure-unspellable', 'field-unspellable'],
            $result->codes(),
        );
    }
}
