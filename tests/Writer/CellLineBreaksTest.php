<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Layout\LayoutWrap;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-L-035, C2-B-184, C2-W-067: a hard break of a pipe table cell is spelled with a continuation row (carve#8724).
 */
final class CellLineBreaksTest extends TestCase
{
    /**
     * @var string
     */
    private const CONTENT = '/children/0/children/0/children/0/children/0/children/0/children/';

    /**
     * @param list<list<\MarkupCarve\Carve\Ast\InlineContent>> $cells
     * @param string $source
     */
    #[DataProvider('breaks')]
    public function testWritesABreakAsAContinuationRow(array $cells, string $source): void
    {
        $document = self::table(...$cells);
        $written = Carve::writeWithDiagnostics($document);

        self::assertSame([$source, []], [$written->source, $written->diagnostics]);
        self::assertTrue(self::readsBack($source, $document));
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{list<list<\MarkupCarve\Carve\Ast\InlineContent>>, string}>
     */
    public static function breaks(): iterable
    {
        [$a, $b, $c, $hard] = [new Text('a'), new Text('b'), new Text('c'), new HardBreak()];

        yield 'two cells' => [[[$a, $hard, $b, $hard, $c], [$a, $hard, $b]], "| a\\ | a\\ |\n+ b\\ | b |\n+ c | |\n"];
        yield 'second cell' => [[[$a], [$a, $hard, $b]], "| a | a\\ |\n+ | b |\n"];
        yield 'two breaks in a row' => [[[$a, $hard, $hard, $b], [$c]], "| a\\ | c |\n+ \\ | |\n+ b | |\n"];
        yield 'at the start' => [[[$hard, $a]], "| \\ |\n+ a |\n"];
        yield 'at the end' => [[[$a, $hard]], "| a\\  |\n"];
        yield 'two at the end' => [[[$a, $hard, $hard]], "| a\\ |\n+ \\  |\n"];
        yield 'alone' => [[[$hard]], "| \\  |\n"];
        yield 'two alone' => [[[$hard, $hard]], "| \\ |\n+ \\  |\n"];
        yield 'inside and at the end' => [[[$a, $hard, $b, $hard]], "| a\\ |\n+ b\\  |\n"];
        yield 'between codes' => [[[new Code('x'), $hard, new Code('y')]], "| `x`\\ |\n+ `y` |\n"];
        yield 'code with a backslash' => [[[new Code('x\\'), new Text(' b'), $hard, $c]], "| `x\\` b\\ |\n+ c |\n"];
        yield 'text with a backslash' => [[[new Text('a\\'), $hard, new Text('\\b')]], "| a\\\\\\ |\n+ \\b |\n"];
        yield 'mark characters' => [[[new Text('*a'), $hard, new Text('b*')]], "| *a\\ |\n+ b* |\n"];
        yield 'backticks' => [[[new Text('`a'), $hard, new Text('b`')]], "| `a\\ |\n+ b` |\n"];
        yield 'pipes' => [[[new Text('a|'), $hard, new Text('|b')]], "| a\\|\\ |\n+ \\|b |\n"];
        yield 'span marks' => [[[new Text('^'), $hard, new Text('<')]], "| ^\\ |\n+ < |\n"];
        yield 'row marker' => [[[$a, $hard, new Text('+ b')]], "| a\\ |\n+ + b |\n"];
        yield 'between marks' => [[[new Strong([$a]), $hard, new Strong([$b])]], "| *a*\\ |\n+ *b* |\n"];
    }

    #[DataProvider('sources')]
    public function testWritesAParsedTableTheSameWithAndWithoutItsRecord(string $source): void
    {
        self::assertSame([$source, $source], [Carve::write(Carve::parse($source)), Carve::format($source)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'header' => ["|= a\\ |\n+ b |\n"];
        yield 'aligned header' => ["|={>} a\\ | c\\ |\n+ b | d |\n"];
        yield 'column span' => ["| a\\ | < | c |\n+ b | | |\n| x | y | z |\n"];
        yield 'row span' => ["| a\\ | c |\n+ b | |\n| ^ | d |\n"];
        yield 'block quote' => ["> | a\\ |\n> + b |\n"];
        yield 'list item' => ["- x\n\n  | a\\ | c |\n  + b | |\n"];
        yield 'list item on its line' => ["- | a\\ | x |\n  + b | |\n"];
        yield 'caption' => ["^[x]\n\n| a\\ |\n+ b |\n^ caption\n"];
        yield 'line block' => ["::: \\\n| a\\ |\n+ b |\n:::\n"];
    }

    public function testMovesTheFragmentOfACoveredRowIntoTheRowOfItsCell(): void
    {
        $document = Carve::parse("| a\\ | b |\n+ x\\ | |\n| ^ | d |\n+ e | |\n");
        $source = Carve::write($document);

        self::assertSame("| a\\ | b |\n+ x\\ | |\n+ e | |\n| ^ | d |\n", $source);
        self::assertTrue(self::readsBack($source, $document));
    }

    public function testJoinsTheFragmentsThatNoHardBreakEnds(): void
    {
        self::assertSame("| a\\ |\n+ b c |\n", Carve::write(Carve::parse("| a\\ |\n+ b |\n+ c |\n")));
    }

    /**
     * @param string $source
     * @param list<array{int, int, int}> $expected The line, the child of the cell and the offset of each wrap.
     */
    #[DataProvider('records')]
    public function testRecordsTheFirstNodeBehindABreak(string $source, array $expected): void
    {
        $wraps = [];
        foreach (Carve::parseWithLayout($source)->layout->nodes as $entry) {
            foreach ($entry->wraps ?? [] as $wrap) {
                $wraps[] = $wrap;
            }
        }

        self::assertSame(
            array_map(static fn (array $wrap): array => [$wrap[0], self::CONTENT . $wrap[1], $wrap[2]], $expected),
            array_map(static fn (LayoutWrap $wrap): array => [$wrap->line, $wrap->path, $wrap->offset], $wraps),
        );
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string, list<array{int, int, int}>}>
     */
    public static function records(): iterable
    {
        yield 'text' => ["| a\\ |\n+ b |\n", [[1, 2, 0]]];
        yield 'mark' => ["| a\\ |\n+ *b* |\n", [[1, 2, 0]]];
        yield 'two breaks' => ["| a\\ |\n+ \\ |\n+ b |\n", [[1, 2, 0], [2, 3, 0]]];
        yield 'joining space behind the break' => ["| a\\ |\n+ b |\n+ c |\n", [[1, 2, 0], [2, 2, 2]]];
        yield 'abbreviation behind the break' => ["| a\\ |\n+ HT b |\n\n*[HT]: x\n", [[1, 2, 0]]];
        yield 'abbreviation before the join' => ["| HT |\n+ b |\n\n*[HT]: x\n", [[1, 1, 1]]];
        yield 'long abbreviation before the join' => ["| HTML |\n+ b |\n\n*[HTML]: x\n", [[1, 1, 1]]];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     * @param string $source
     * @param list<string> $losses The paths below the cell.
     */
    #[DataProvider('forms')]
    public function testSplitsTheMarksAroundABreak(array $content, string $source, array $losses): void
    {
        $document = self::table($content);
        $before = serialize($document);
        $written = Carve::writeWithDiagnostics($document);

        self::assertSame([$source, $losses], [$written->source, self::losses($written->diagnostics)]);
        self::assertSame($source, Carve::format($source));
        self::assertSame($before, serialize($document));
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<string>}>
     */
    public static function forms(): iterable
    {
        [$a, $b, $c, $hard] = [new Text('a'), new Text('b'), new Text('c'), new HardBreak()];
        $broken = [$a, $hard, $b];

        yield 'mark' => [[new Strong($broken), new Text(' c')], "| *a*\\ |\n+ *b* c |\n", ['0']];
        yield 'nested mark' => [
            [new Strong([new Text('x '), new Emphasis($broken), new Text(' y')])],
            "| *x /a/*\\ |\n+ */b/ y* |\n",
            ['0', '0/1'],
        ];

        yield 'two breaks' => [[new Strong([...$broken, $hard, $c])], "| *a*\\ |\n+ *b*\\ |\n+ *c* |\n", ['0']];
        yield 'at the end of the mark' => [[new Strong([$a, $hard])], "| *a*\\  |\n", ['0']];
        yield 'at the start of the mark' => [[new Strong([$hard, $b])], "| \\ |\n+ *b* |\n", ['0']];
        yield 'link' => [[new Link($broken, 'u')], "| [a](u)\\ |\n+ [b](u) |\n", ['0']];
        yield 'link with a line feed in its tooltip' => [
            [new Link($broken, 'u', "x\ny")],
            "| [a](u \"x y\")\\ |\n+ [b](u \"x y\") |\n",
            ['0', '0/tooltip'],
        ];

        yield 'span with an id and a class' => [
            [new Span($broken, new Attributes('i', ['c']))],
            "| [a]{#i .c}\\ |\n+ [b]{.c} |\n",
            ['0'],
        ];

        yield 'span with an id' => [[new Span($broken, new Attributes('i'))], "| [a]{#i}\\ |\n+ [b]{} |\n", ['0']];
        yield 'small caps' => [[new SmallCaps($broken)], "| a\\ |\n+ b |\n", ['0']];
        yield 'note' => [[new InlineFootnote($broken), $hard, $c], "| ^[a\\ b]\\ |\n+ c |\n", ['0/1']];
        yield 'extension' => [[new InlineExtension($broken, 'kbd')], "| :kbd[a\\ b] |\n", ['0/1']];
        yield 'mark in a note' => [[new InlineFootnote([new Strong($broken)])], "| ^[*a\\ b*] |\n", ['0/0/1']];
        yield 'soft break in a mark' => [[new Strong([$a, new SoftBreak(), $b]), $hard, $c], "| *a b*\\ |\n+ c |\n", ['0/1']];
        yield 'blank behind the break' => [[$a, $hard, new Text(' b')], "| a\\ |\n+ b |\n", ['2/value']];
        yield 'text of a blank behind the break' => [
            [new Strong([$a]), $hard, new Text(' '), new Code('k')],
            "| *a*\\ |\n+ `k` |\n",
            ['2/value'],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     * @param string $source
     * @param list<string> $losses The paths below the cell.
     */
    #[DataProvider('comments')]
    public function testReportsWhatALineCommentTakesFromTheRow(array $content, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(self::table($content));

        self::assertSame([$source, $losses], [$written->source, self::losses($written->diagnostics)]);
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<string>}>
     */
    public static function comments(): iterable
    {
        [$a, $b, $hard, $soft] = [new Text('a'), new Text('b'), new HardBreak(), new SoftBreak()];
        $comment = new Comment(CommentForm::Line, 'x');
        $slashed = new Comment(CommentForm::Line, 'x\\');

        yield 'break' => [[$comment, $hard, $b], "| %% x\\ |\n+ b |\n", ['0/value', '1']];
        yield 'second row' => [[$a, $hard, $comment, $hard, $b], "| a\\ |\n+ %% x\\ |\n+ b |\n", ['2/value', '3']];
        yield 'text before the break' => [
            [$comment, $soft, $a, $hard, $b],
            "| %% x a\\ |\n+ b |\n",
            ['0/value', '1', '2/value', '3'],
        ];

        yield 'backslash that ends the comment' => [[$slashed, $soft, $b], "| %% x\\ b |\n", ['0/value', '1', '2/value']];
        yield 'backslash that pairs with the break' => [
            [$slashed, $hard, $a, $soft, $b],
            "| %% x\\\\ a b |\n",
            ['0/value', '1', '2/value', '3', '4/value'],
        ];

        yield 'inside a mark' => [[new Strong([$comment, $hard, $b])], "| {* %% x*}\\ |\n+ *b* |\n", ['0', '0/0/value', '0/1']];
    }

    public function testABreakAddedBehindARecordedRowKeepsTheRow(): void
    {
        $parsed = Carve::parseWithLayout("| %% x |\n+ a |\n");
        $added = [['type' => 'hard_break'], ['type' => 'text', 'value' => 'b']];
        $tree = WriterTree::of($parsed->tree);
        array_push($tree['children'][0]['children'][0]['children'][0]['children'][0]['children'][0]['children'], ...$added);

        self::assertStringStartsWith(
            "| %% x |\n+ a\\ |\n+ b |\n",
            Carve::writeWithDiagnostics(Opts::document($tree), layout: $parsed->layout)->source,
        );
    }

    public function testThePartsOfASplitReferenceKeepItsTarget(): void
    {
        $document = Carve::parse("[a\\\nb][]\n\n| x |\n\n[a b]: /ab\n[a]: /a\n[b]: /b\n");
        [$paragraph, , $definition] = $document->children;
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $table = self::table($paragraph->children)->children[0];
        $written = Carve::writeWithDiagnostics($document->withChildren([$table, $definition, ...array_slice($document->children, 3)]));

        self::assertStringStartsWith("| [a][a\\ b]\\ |\n+ [b][a\\ b] |\n", $written->source);
        self::assertSame(['0'], self::losses($written->diagnostics));
    }

    public function testASplitReferenceWithAnEscapedPipeInItsKeyKeepsItsForm(): void
    {
        $document = Carve::parse("[a\\|b\\\nc][]\n\n[a|b c]: /x\n");
        [$paragraph, $definition] = $document->children;
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $table = self::table($paragraph->children)->children[0];
        $source = Carve::writeWithDiagnostics($document->withChildren([$table, $definition]))->source;

        self::assertStringStartsWith("| [a\\|b][]\\ |\n+ [c][] |\n", $source);
        $read = Carve::parse($source)->children[0];
        self::assertInstanceOf(Table::class, $read);
        self::assertCount(1, $read->columns);
    }

    public function testKeepsTheSpaceOfEachSoftBreakBehindAnEscapedBackslash(): void
    {
        $content = [new Text('a\\'), new SoftBreak(), new SoftBreak(), new Text('b')];

        self::assertSame("| a\\\\  b |\n", Carve::writeWithDiagnostics(self::table($content))->source);
    }

    public function testARecordedRowEndsTheLineComment(): void
    {
        $parsed = Carve::parseWithLayout("| %% x |\n+ a\\ |\n+ b |\n");
        $tree = json_encode(WriterTree::of($parsed->tree), JSON_THROW_ON_ERROR);
        $edited = Opts::document(json_decode(str_replace('"value":"b"', '"value":"c"', $tree), true, 512, JSON_THROW_ON_ERROR));

        self::assertSame("| %% x |\n+ a\\ |\n+ c |\n", Carve::write($edited, layout: $parsed->layout));
    }

    /**
     * carve#8759: a recorded row can start behind a break, so it adds no row of its own.
     *
     * @param string $source
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $added
     * @param string $expected
     * @param list<string> $losses The paths below the cell.
     */
    #[DataProvider('addedBreaks')]
    public function testAnAddedBreakKeepsTheRecordedRowsOfALineComment(
        string $source,
        array $added,
        string $expected,
        array $losses = [],
    ): void {
        $parsed = Carve::parseWithLayout($source);
        $paragraph = $parsed->tree->children[0]->children[0]->children[0]->children[0]->children[0] ?? null;
        self::assertInstanceOf(CellParagraph::class, $paragraph);
        $edited = self::table([...$paragraph->children, ...$added]);
        $written = Carve::writeWithDiagnostics($edited, null, $parsed->layout);

        self::assertSame([$expected, $losses], [$written->source, self::losses($written->diagnostics)]);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<\MarkupCarve\Carve\Ast\InlineContent>, 2: string, 3?: list<string>}>
     */
    public static function addedBreaks(): iterable
    {
        [$a, $b, $c, $hard] = [new Text('a'), new Text('b'), new Text('c'), new HardBreak()];
        $rows = "| %% x |\n+ a\\ |\n+ b";

        yield 'one break' => [$rows . " |\n", [$hard, $c], $rows . "\\ |\n+ c |\n"];
        yield 'two breaks' => [$rows . " |\n", [$hard, $c, $hard, $b], $rows . "\\ |\n+ c\\ |\n+ b |\n"];
        yield 'behind a recorded row without a break' => [$rows . " |\n+ c |\n", [$hard, $a], $rows . " |\n+ c\\ |\n+ a |\n"];
        yield 'in small caps' => [$rows . " |\n", [new SmallCaps([$hard, $c])], $rows . "\\ |\n+ c |\n", ['4']];
        yield 'behind a comment that ends in a backslash' => ["| %% x\\ |\n+ a |\n", [$hard, $b], "| %% x\\ |\n+ a\\ |\n+ b |\n"];
    }

    public function testEveryMixOfUpToThreeNodesReadsBack(): void
    {
        $parts = [new Text('a'), new HardBreak(), new Code('x'), new Strong([new Text('b')]), new Text('*'), new Text('_ ')];
        $mixes = [[]];
        $failures = [];
        $count = 0;
        for ($at = 0; isset($mixes[$at]); $at++) {
            $content = $mixes[$at];
            $last = $content === [] ? null : $content[count($content) - 1];
            if (in_array($parts[1], $content, true)) {
                $count++;
                $document = self::table($content, [new Text('c')]);
                $written = Carve::writeWithDiagnostics($document);
                // The blanks that end a cell are its padding.
                $same = $last === $parts[5] || self::readsBack($written->source, $document);
                if ($written->diagnostics !== [] || Carve::format($written->source) !== $written->source || !$same) {
                    $failures[] = $written->source;
                }
            }
            foreach (count($content) < 3 ? $parts : [] as $part) {
                // Two texts or two codes side by side read back as one.
                if ($last === null || $part::class !== $last::class || $part instanceof HardBreak) {
                    $mixes[] = [...$content, $part];
                }
            }
        }

        self::assertGreaterThan(50, $count);
        self::assertSame([], $failures);
    }

    #[DataProvider('wrappers')]
    public function testACellTakesTimeInStepWithItsBreaks(bool $marked): void
    {
        $table = static function (int $breaks) use ($marked): Document {
            $content = [];
            for ($at = 0; $at < $breaks; $at++) {
                $content[] = new Text('a');
                $content[] = new HardBreak();
            }
            $content[] = new Text('b');

            return self::table($marked ? [new Strong($content)] : $content);
        };
        [$small, $large] = [$table(100), $table(500)];
        $run = static fn (Document $document): string => Carve::format(Carve::writeWithDiagnostics($document)->source);

        self::assertLessThanOrEqual(
            Linearity::LIMIT,
            Linearity::excess(static fn (): string => $run($small), static fn (): string => $run($large), 5, 1),
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function wrappers(): iterable
    {
        yield 'in the cell' => [false];
        yield 'inside a strong' => [true];
    }

    /**
     * carve#8751: a ruby base is written flat into the row, so a mark in it splits around a break (C2-W-067, C2-A-175).
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     * @param string $source
     * @param list<string> $losses The paths below the cell.
     */
    #[DataProvider('rubies')]
    public function testSplitsAMarkInARubyBase(array $content, string $source, array $losses): void
    {
        $document = self::table($content);
        $before = serialize($document);
        $written = Carve::writeWithDiagnostics($document);

        self::assertSame([$source, $losses], [$written->source, self::losses($written->diagnostics)]);
        self::assertSame($before, serialize($document));
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<string>}>
     */
    public static function rubies(): iterable
    {
        [$a, $b, $c, $hard] = [new Text('a'), new Text('b'), new Text('c'), new HardBreak()];
        $ruby = static fn (array $base, ?array $annotation = null): Ruby => new Ruby([new RubyPair($base, $annotation ?? [$c])]);

        yield 'in a ruby base' => [[$ruby([new Strong([$a, $hard, $b])])], "| *a*\\ |\n+ *b*(c) |\n", ['0', '0/pairs/0/base/0']];
        yield 'in a ruby base behind a word' => [
            [new Text('p'), $ruby([new Strong([$a, $hard, $b])])],
            "| p{*a*}\\ |\n+ *b*(c) |\n",
            ['1', '1/pairs/0/base/0'],
        ];

        yield 'between text in a ruby base' => [
            [new Text('x '), $ruby([new Text('p'), new Strong([$a, $hard, $b]), new Text('q')]), new Text(' y')],
            "| x p{*a*}\\ |\n+ {*b*}q(c) y |\n",
            ['1', '1/pairs/0/base/1'],
        ];

        yield 'in a nested ruby base' => [
            [$ruby([$ruby([new Emphasis([$a, $hard, $b])])])],
            "| /a/\\ |\n+ /b/(c)(c) |\n",
            ['0', '0/pairs/0/base/0', '0/pairs/0/base/0/pairs/0/base/0'],
        ];

        yield 'around a ruby, which stays whole' => [
            [new Strong([$ruby([$a, $hard, $b])])],
            "| *a\\ b(c)* |\n",
            ['0/0', '0/0/pairs/0/base/1'],
        ];

        yield 'in a ruby annotation' => [
            [$ruby([$a], [new Strong([$b, $hard, $c])])],
            "| a(*b\\ c*) |\n",
            ['0', '0/pairs/0/annotation/0/1'],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> ...$cells
     */
    private static function table(array ...$cells): Document
    {
        $row = new TableRow(array_map(
            static fn (array $nodes): TableCell => new TableCell([new CellParagraph($nodes)], false),
            array_values($cells),
        ));
        $columns = array_map(static fn (): TableColumn => new TableColumn(), array_values($cells));

        return new Document([new Table([new TableBody([$row])], $columns)]);
    }

    private static function readsBack(string $source, Document $document): bool
    {
        $shape = static fn (Document $tree): string => (string)preg_replace(
            '/,"pos":\{[^}]*\}/',
            '',
            json_encode(WriterTree::of($tree)['children'], JSON_THROW_ON_ERROR),
        );

        return $shape(Carve::parse($source)) === $shape($document);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string>
     */
    private static function losses(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $entry): string => str_replace('/children/', '/', substr((string)$entry->path, strlen(self::CONTENT))),
            $diagnostics,
        ));
    }
}
