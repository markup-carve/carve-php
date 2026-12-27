<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\CarveTreeError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A delimited table holds no comment (C2-A-082), so a table with one is a pipe table (C2-W-066, carve-php#7949).
 */
final class TableCommentForm7949Test extends TestCase
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param string $source
     * @param list<string> $losses The code and the path below `/children/0/children`.
     */
    #[DataProvider('tables')]
    public function testWritesTheTable(Table $table, string $source, array $losses): void
    {
        $tree = new Document([$table]);
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' '
                . substr((string)$entry->path, strlen('/children/0/children')),
            $written->diagnostics,
        ));
        // C2-A-086 orders the groups only, so the reader takes a comment at any place among them.
        self::assertSame($source, Carve::writeWithDiagnostics(Carve::decodeTree(Carve::encodeTree($tree)))->source);
    }

    public function testRefusesGroupsOutOfOrderAroundAComment(): void
    {
        $tree = new Document([
            new Table([
                new TableFoot([self::row('f')]),
                new Comment(CommentForm::Line, 'c'),
                new TableBody([self::row('b')]),
            ], [new TableColumn()]),
        ]);

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('table-group-order at /children/0/children/2');
        Carve::decodeTree(Carve::encodeTree($tree));
    }

    public function testARecordedDelimitedFormGivesWayToTheComment(): void
    {
        $tree = new Document([
            new Table(
                [new TableBody([self::row('a'), new Comment(CommentForm::Line, 'c'), self::row('b')])],
                [new TableColumn()],
            ),
        ]);
        $layout = Carve::parseWithLayout("{table header-rows=0}\n```csv\na\nb\n```\n")->layout;

        self::assertSame("| a |\n%% c\n| b |\n", Carve::write($tree, null, $layout));
    }

    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Ast\Node\Table, string, list<string>}>
     */
    public static function tables(): iterable
    {
        $comment = new Comment(CommentForm::Line, 'c');
        $blank = self::row(' a');
        $value = '/children/0/children/0/children/0/value';

        // CC-9423
        yield 'in front of the rows' => [
            new Table([$comment, new TableBody([$blank])], [new TableColumn()]),
            "%% c\n|  a |\n",
            ['structure-unspellable /0', 'field-unspellable /1/children/0' . $value],
        ];

        yield 'among the rows' => [
            new Table([new TableBody([$blank, $comment, self::row('b')])], [new TableColumn()]),
            "|  a |\n%% c\n| b |\n",
            ['field-unspellable /0/children/0' . $value],
        ];

        yield 'after the last row of the body' => [
            new Table([new TableBody([$blank, $comment])], [new TableColumn()]),
            "|  a |\n%% c\n+ |\n",
            ['field-unspellable /0/children/0' . $value],
        ];

        yield 'after the rows' => [
            new Table([new TableBody([$blank]), $comment], [new TableColumn()]),
            "|  a |\n%% c\n",
            ['field-unspellable /0/children/0' . $value],
        ];

        yield 'after the head' => [
            new Table([new TableHead([self::row('h', true), $comment]), new TableBody([$blank])], [new TableColumn()]),
            "|= h |\n%% c\n|  a |\n",
            ['field-unspellable /1/children/0' . $value],
        ];

        // The comment reads back in the group above, so it is the node that is lost there.
        yield 'between the head and the body' => [
            new Table([new TableHead([self::row('h', true)]), $comment, new TableBody([$blank])], [new TableColumn()]),
            "|= h |\n%% c\n|  a |\n",
            ['structure-unspellable /1', 'field-unspellable /2/children/0' . $value],
        ];

        yield 'between two bodies' => [
            new Table([new TableBody([$blank]), $comment, new TableBody([self::row('b')])], [new TableColumn()]),
            "{body-rows=1,1}\n|  a |\n%% c\n| b |\n",
            ['field-unspellable /0/children/0' . $value, 'structure-unspellable /1'],
        ];

        yield 'two comments between the head and the body, no blank' => [
            new Table(
                [new TableHead([self::row('h', true)]), $comment, new Comment(CommentForm::Line, 'd'), new TableBody([self::row('b')])],
                [new TableColumn()],
            ),
            "|= h |\n%% c\n%% d\n| b |\n",
            ['structure-unspellable /1', 'structure-unspellable /2'],
        ];

        yield 'no comment' => [
            new Table([new TableBody([$blank])], [new TableColumn()]),
            "{table header-rows=0}\n```csv\n a\n```\n",
            [],
        ];
    }

    private static function row(string $text, bool $header = false): TableRow
    {
        return new TableRow([new TableCell([new CellParagraph([new Text($text)])], $header)]);
    }
}
