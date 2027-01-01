<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124: a comment that leaves its table is reported itself beside another loss, not the table around it (carve-php#7959).
 */
final class TableFrontComment7959Test extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param string $source
     * @param list<string> $losses The code and the path below the table.
     * @param int $columns
     */
    #[DataProvider('tables')]
    public function testNamesTheComment(array $children, string $source, array $losses, int $columns = 1): void
    {
        $table = new Table(
            $children,
            array_fill(0, $columns, new TableColumn()),
            caption: new Caption([new Paragraph([new Text('v')])]),
        );
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph([new Text('p')]), $table]));

        self::assertSame("p\n\n" . $source . "^ v\n", $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' '
                . substr((string)$entry->path, strlen('/children/1')),
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{
     *     0: list<\MarkupCarve\Carve\Ast\Node>,
     *     1: string,
     *     2: list<string>,
     *     3?: int
     * }>
     */
    public static function tables(): iterable
    {
        $c = new Comment(CommentForm::Line, 'c');
        $lossy = self::row('a', new Attributes(classes: ['a b']));
        $line = "|{class=\"a b\"} a |\n";
        $head = new TableHead([self::row('h', null, true)]);
        $attrs = '/children/0/children/0/attrs';

        // CC-9422
        yield 'in front of the rows' => [
            [$c, new TableBody([$lossy])],
            "%% c\n" . $line,
            ['structure-unspellable /children/0', 'field-unspellable /children/1' . $attrs],
        ];

        // CC-9371
        yield 'in front of the rows, no other loss' => [
            [$c, new TableBody([self::row('a')])],
            "%% c\n| a |\n",
            ['structure-unspellable '],
        ];

        yield 'two in front of a head' => [
            [$c, $c, $head, new TableBody([$lossy])],
            "%% c\n%% c\n|= h |\n" . $line,
            ['structure-unspellable /children/0', 'structure-unspellable /children/1', 'field-unspellable /children/3' . $attrs],
        ];

        yield 'in front of the first row of the body' => [
            [new TableBody([$c, $lossy])],
            "%% c\n" . $line,
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/0/children/1/children/0/attrs'],
        ];

        yield 'among the rows' => [
            [new TableBody([$lossy, $c, self::row('b')])],
            $line . "%% c\n| b |\n",
            ['field-unspellable /children/0' . $attrs],
        ];

        yield 'after the rows' => [
            [new TableBody([$lossy]), $c],
            $line . "%% c\n",
            ['field-unspellable /children/0' . $attrs],
        ];

        yield 'in front of, among and after the rows' => [
            [$c, new TableBody([$lossy, $c, self::row('b')]), $c],
            "%% c\n" . $line . "%% c\n| b |\n%% c\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/1' . $attrs],
        ];

        // The write of the blank reported the equal comment behind the rows.
        yield 'in front of and after a row with a blank' => [
            [$c, new TableBody([self::row(' a')]), $c],
            "%% c\n|  a |\n%% c\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/1/children/0/children/0/children/0/children/0/value'],
        ];

        yield 'in front of the head and of the body' => [
            [$c, $head, $c, new TableBody([$c, self::row('b')])],
            "%% c\n|= h |\n%% c\n%% c\n| b |\n",
            ['structure-unspellable /children/0', 'structure-unspellable /children/2', 'structure-unspellable /children/3/children/0'],
        ];

        yield 'with a blank at the end of the comment after the rows' => [
            [$c, new TableBody([self::row('a')]), new Comment(CommentForm::Line, 'd ')],
            "%% c\n| a |\n%% d\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/2/value'],
        ];

        // The lost column has a report of its own.
        yield 'with a column that no row has' => [
            [$c, new TableBody([$lossy])],
            "%% c\n" . $line,
            ['field-unspellable /columns', 'structure-unspellable /children/0', 'field-unspellable /children/1' . $attrs],
            2,
        ];
    }

    /**
     * @param int $columns
     * @param list<string> $expected The reports in front of the one of the column.
     */
    #[TestWith([1, ['/children/0/children/0']])]
    #[TestWith([2, ['/children/0/columns', '/children/0/children/0']])]
    public function testAReportInOneColumnHidesNoLostColumn(int $columns, array $expected): void
    {
        $lossy = new TableColumn(attrs: new Attributes(classes: ['a b']));
        $table = new Table(
            [new Comment(CommentForm::Line, 'c'), new TableBody([self::row('a')])],
            [$lossy, ...array_fill(0, $columns - 1, new TableColumn())],
        );
        $paths = array_map(
            static fn (Diagnostic $entry): ?string => $entry->path,
            Carve::writeWithDiagnostics(new Document([$table]))->diagnostics,
        );

        self::assertSame([...$expected, '/children/0/columns/0/attrs'], $paths);
    }

    private static function row(string $text, ?Attributes $attrs = null, bool $header = false): TableRow
    {
        return new TableRow([new TableCell([new CellParagraph([new Text($text)])], $header, attrs: $attrs)]);
    }
}
