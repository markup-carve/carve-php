<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Six shapes of a supplied tree, and their sibling shapes (carve#8760).
 */
final class SuppliedShapes8760Test extends TestCase
{
    /**
     * @var string
     */
    private const NODE = 'structure-unspellable ';

    /**
     * @var string
     */
    private const FIELD = 'field-unspellable ';

    /**
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param string $source
     * @param list<string> $losses The code and the path below `/children`.
     */
    #[DataProvider('shapes')]
    public function testWritesTheShape(array $blocks, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(new Document($blocks));

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_values(array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . substr((string)$entry->path, strlen('/children')),
            $written->diagnostics,
        )));
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\BlockContent>, string, list<string>}>
     */
    public static function shapes(): iterable
    {
        [$a, $b, $z, $empty] = [new Text('a'), new Text('b'), new Paragraph([new Text('z')]), new Text('')];
        $key = static fn (string $key, ?string $lang = null): Abbreviation => new Abbreviation($key, 'abbr', lang: $lang);
        [$node, $field] = [self::NODE, self::FIELD];

        // C2-W-117: the two marks of a pair without content are text.
        yield 'a strong around an empty text' => [[new Paragraph([$a, new Strong([$empty]), $b])], "ab\n", [$node . '/0/children/1']];
        yield 'an emphasis around two empty texts' => [
            [new Paragraph([$a, new Emphasis([$empty, $empty]), $b])], "ab\n", [$node . '/0/children/1'],
        ];

        yield 'a strong around empty small caps' => [
            [new Paragraph([$a, new Strong([new SmallCaps([])]), $b])], "ab\n", [$node . '/0/children/1'],
        ];

        yield 'an emphasis around an empty strong' => [
            [new Paragraph([$a, new Emphasis([new Strong([$empty])]), $b])], "ab\n", [$node . '/0/children/1'],
        ];

        yield 'an empty strong before a pair' => [
            [new Paragraph([$a, new Strong([$empty]), new Delete([$b])])], "a{-b-}\n", [$node . '/0/children/1'],
        ];

        yield 'an empty emphasis with a language' => [
            [new Paragraph([new Strong([$a]), new Emphasis([$empty], lang: 'fr')])], "*a*\n", [$node . '/0/children/1'],
        ];

        yield 'a heading of an empty pair' => [[new Heading([new Strong([$empty])], 1), $z], "z\n", [$node . '/0']];
        yield 'a heading of an empty pair with a language' => [[new Heading([new Strong([], lang: 'fr')], 1), $z], "z\n", [$node . '/0']];
        yield 'a heading of an empty pair in small caps' => [
            [new Heading([new SmallCaps([new Strong([$empty])])], 1), $z], "z\n", [$node . '/0'],
        ];

        yield 'a heading of an empty pair and a break' => [
            [new Heading([new Strong([$empty]), new SoftBreak()], 1), $z], "z\n", [$node . '/0'],
        ];

        yield 'a heading of a break beside an empty pair' => [
            [new Heading([new SoftBreak()], 1), new Paragraph([$a, new Strong([$empty]), $b])],
            "=\n\nab\n",
            [$node . '/0/children/0', $node . '/1/children/1'],
        ];

        // C2-W-124: `""` reads back as a title without content.
        $div = static fn (Text ...$title): Div => new Div([new Paragraph([$a])], array_values($title));

        yield 'an empty title' => [[$div($empty)], "::: \"\"\na\n:::\n", [$node . '/0/title/0']];
        yield 'a title of a blank' => [[$div(new Text(' '))], "::: \" \"\na\n:::\n", [$field . '/0/title/0/value']];
        yield 'a title of two blanks' => [
            [$div(new Text(' '), new Text(' '))],
            "::: \"  \"\na\n:::\n",
            [$field . '/0/title/0/value', $field . '/0/title/1/value'],
        ];

        yield 'a title without content' => [[$div()], "::: \"\"\na\n:::\n", []];

        // C2-W-020: the line ending of the leaf takes the line feed.
        $ending = new Text("a\n");

        yield 'a heading that ends in a line feed' => [[new Heading([$ending], 1), $z], "= a\n\nz\n", [$field . '/0/children/0/value']];
        yield 'a paragraph that ends in a line feed' => [[new Paragraph([$ending]), $z], "a\n\nz\n", [$field . '/0/children/0/value']];
        yield 'a term that ends in a line feed' => [
            [new DefinitionList([new DefinitionTerm([$ending]), new DefinitionDescription([$z])])],
            ":: a\n: z\n",
            [$field . '/0/children/0/children/0/value'],
        ];

        // C2-I-048, C2-I-055: a key takes no escape, so the pair around it keeps its braces.
        $inner = [$node . '/0/children/0/children/0'];

        yield 'a key with a braced strong' => [
            [new Paragraph([new Strong([$key('x{*abc*}b*', 'fr')])])], "{*x{*abc*}b*{:fr}*}\n", $inner,
        ];

        yield 'a key that ends in the mark' => [[new Paragraph([new Strong([$key('xb*')])])], "{*xb**}\n", $inner];
        yield 'a key with a braced emphasis' => [
            [new Paragraph([new Emphasis([$key('x{/abc/}b/', 'fr')])])], "{/x{/abc/}b/{:fr}/}\n", $inner,
        ];

        yield 'a key without the mark' => [[new Paragraph([new Strong([$key('x', 'fr')])])], "*x{:fr}*\n", $inner];
        yield 'a key in another pair' => [[new Paragraph([new Highlight([$key('b*', 'fr')])])], "{=b*{:fr}=}\n", $inner];
        yield 'a key behind text with the mark' => [
            [new Paragraph([new Text('q* '), $key('b*', 'fr')])], "q* b*{:fr}\n", [$node . '/0/children/1'],
        ];

        // C2-W-146: a text with the characters of a key keeps its escape.
        yield 'a key behind a tag' => [
            [new Paragraph([new Text('hey <b> text '), $key('<')])], "hey \\<b> text <\n", [$node . '/0/children/1'],
        ];

        yield 'two keys before a tag' => [
            [new Paragraph([$key('q*'), new Text(' '), $key('b*'), new Text(' <b>')])],
            "q* b* \\<b>\n",
            [$node . '/0/children/0', $node . '/0/children/2'],
        ];

        // C2-A-069: a line of a line block is its own inline content.
        $lines = static fn (array ...$lines): LineBlock => new LineBlock(array_map(
            static fn (array $nodes): Line => new Line($nodes),
            array_values($lines),
        ));
        $line = $node . '/0/children/0/children/';

        yield 'a strong over two lines' => [[$lines([new Strong([new Text("a\nb")])])], "::: |\n*a\nb*\n:::\n", [$line . '0']];
        yield 'two marks over two lines' => [
            [$lines([new Emphasis([new Strong([new Text("a\nb")])])])], "::: |\n/*a\nb*/\n:::\n", [$line . '0', $line . '0/children/0'],
        ];

        yield 'a text beside a mark over two lines' => [
            [$lines([new Text("a\nb"), new Emphasis([new Text("c\nd")])], [new Text('e')])],
            "::: |\na\nb{/c\nd/}\ne\n:::\n",
            [$field . '/0/children/0/children/0/value', $line . '1'],
        ];
    }

    public function testAlignedRowsKeepOneWidthBesideAKey(): void
    {
        $row = static fn (Text|Abbreviation ...$nodes): TableRow => new TableRow([
            new TableCell([new CellParagraph(array_values($nodes))], false),
        ]);
        $rows = [...array_fill(0, 3, $row(new Text('a'))), $row(new Text('a '), new Abbreviation('<x>', 'abbr'))];
        $table = new Table([new TableBody($rows)], [new TableColumn()]);
        $source = Carve::writeWithDiagnostics(new Document([$table]), new Options(alignTables: true))->source;

        self::assertCount(1, array_unique(array_map(strlen(...), explode("\n", rtrim($source)))), $source);
    }

    public function testCrossedMarksTakeTimeInStepWithTheLines(): void
    {
        $document = static fn (int $size): Document => new Document([
            new LineBlock(array_fill(0, $size, new Line([new Strong([new Text("a\nb")]), new Emphasis([new Text('')])]))),
        ]);
        [$small, $large] = [$document(50), $document(400)];
        $run = static fn (Document $tree): string => Carve::writeWithDiagnostics($tree)->source;

        self::assertLessThanOrEqual(
            Linearity::LIMIT,
            Linearity::excess(static fn (): string => $run($small), static fn (): string => $run($large), 8, 1),
        );
    }
}
