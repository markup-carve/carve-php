<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117, C2-W-124: what stands beside a node that does not read back keeps its escapes, and only that node
 * is reported (carve#8812).
 */
final class LateLosses8812Test extends TestCase
{
    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Ast\Node, 1: string, 2: array<string>}>
     */
    public static function blankLineNodes(): array
    {
        $raw = static fn (): RawInline => new RawInline('html', "a\n\nb");
        $text = static fn (string $value): Text => new Text($value);
        $first = ['/children/0/children/0'];
        $inside = ['/children/0/children/0/children/0'];

        return [
            'raw inline' => [new Paragraph([$raw(), $text(' *x* [c](d)')]), "`a\n\nb`{=html} \\*x* \\[c](d)\n", $first],
            'formula' => [
                new Paragraph([new Math(false, "a\n\nb"), $text(' *x* [c](d)')]),
                "$`a\n\nb` \\*x* \\[c](d)\n",
                $first,
            ],
            'braced comment' => [
                new Paragraph([new Comment(CommentForm::Braced, "a\n\nb"), $text(' *x* [c](d)')]),
                "{% a\n\nb %} \\*x* \\[c](d)\n",
                $first,
            ],
            'in front of it too' => [
                new Paragraph([$text('*x*'), $raw(), $text(' *y*')]),
                "\\*x*`a\n\nb`{=html} \\*y*\n",
                ['/children/0/children/1'],
            ],
            'between two' => [
                new Paragraph([$raw(), $text(' *x* '), $raw(), $text(' *y*')]),
                "`a\n\nb`{=html} \\*x* `a\n\nb`{=html} \\*y*\n",
                ['/children/0/children/0', '/children/0/children/2'],
            ],
            'on the next line' => [
                new Paragraph([$raw(), $text(' *x*'), new SoftBreak(), $text('*y*')]),
                "`a\n\nb`{=html} \\*x*\n\\*y*\n",
                $first,
            ],
            'in its link' => [
                new Paragraph([new Link([$raw(), $text(' *x*')], 'u'), $text(' /z/')]),
                "[`a\n\nb`{=html} \\*x*](u) \\/z/\n",
                $inside,
            ],
            'behind its mark' => [new Paragraph([new Strong([$raw()]), $text(' /x/')]), "*`a\n\nb`{=html}* \\/x/\n", $inside],
            'in a quote' => [new BlockQuote([new Paragraph([$raw(), $text(' *x*')])]), "> `a\n>\n> b`{=html} \\*x*\n", $inside],
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('blankLineNodes')]
    public function testTextBesideANodeOverABlankLineKeepsItsEscapes(Node $block, string $source, array $losses): void
    {
        $this->assertSame([$source, $losses], $this->written($block));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function imports(): array
    {
        return [
            'comment' => ["<p><!--a\n\nb--> *x* [c](d)</p>", "`<!--a\n\nb-->`{=html} \\*x* \\[c](d)\n"],
            'formula' => ["<p><span class=\"math inline\">\\(a\n\nb\\)</span> *x*</p>", "$`a\n\nb` \\*x*\n"],
        ];
    }

    #[DataProvider('imports')]
    public function testImportKeepsThem(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html', 'rawHtml' => true]));

        $this->assertSame($source, $result->source);
    }

    public function testTheRepairStaysInItsParagraph(): void
    {
        $blocks = [];
        for ($at = 0; $at < 12; $at++) {
            $blocks[] = new Paragraph([new RawInline('html', "a\n\nb"), new Text(" *x$at*")]);
            $blocks[] = new Paragraph([new Text("same *y$at*")]);
        }
        [$source, $losses] = $this->written(...$blocks);

        $this->assertSame(12, substr_count($source, "`a\n\nb`{=html} \\*x"));
        $this->assertSame(12, substr_count($source, 'same \*y'));
        $this->assertSame(array_map(static fn (int $at): string => '/children/' . 2 * $at . '/children/0', range(0, 11)), $losses);
    }

    /**
     * @return array<string, array{0: array<\MarkupCarve\Carve\Ast\Node\Text>}>
     */
    public static function blankCells(): array
    {
        return [
            'two texts' => [[new Text(' b'), new Text(' *c*')]],
            'one text' => [[new Text(' b *c*')]],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node\Text> $texts
     */
    #[DataProvider('blankCells')]
    public function testCellThatStartsWithABlankKeepsTheEscapesBehindIt(array $texts): void
    {
        $row = new TableRow([
            new TableCell([new CellParagraph($texts)], false),
            new TableCell([new CellParagraph([new Image('i.png', 'i')])], false),
        ]);
        $table = new Table([new TableBody([$row])], [new TableColumn(), new TableColumn()]);

        $this->assertSame("|  b \\*c* | ![i](i.png) |\n", $this->written($table)[0]);
    }

    /**
     * @return array<string, array{0: list<\MarkupCarve\Carve\Ast\Node\Line>, 1: list<string>}>
     */
    public static function crossedLines(): array
    {
        $broken = static fn (): Emphasis => new Emphasis([new Text('a'), new SoftBreak(), new Text('b')]);
        $link = static fn (): Link => new Link([new InlineFootnote([new Text('x')])], 'u');
        $line = '/children/0/children/0/children/';

        return [
            'image on another line' => [
                [new Line([new Image("a\nb", 'x')]), new Line([$broken()])],
                [$line . '0', '/children/0/children/1/children/0', '/children/0/children/1/children/0/children/1'],
            ],
            'link on another line' => [
                [new Line([$link()]), new Line([$broken()])],
                [$line . '0', '/children/0/children/1/children/0', '/children/0/children/1/children/0/children/1'],
            ],
            'link on its line' => [
                [new Line([$link(), new Text(' q '), $broken()])],
                [$line . '0', $line . '2', $line . '2/children/1'],
            ],
            'link beside one that reads back' => [
                [new Line([$link(), new Text(' '), new Link([new Text('l')], 'u'), new Text(' q '), $broken()])],
                [$line . '0', $line . '4', $line . '4/children/1'],
            ],
            'code that reads back' => [
                [new Line([new Code('c'), new Text(' q '), $broken()])],
                [$line . '2', $line . '2/children/1'],
            ],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node\Line> $lines
     * @param list<string> $losses
     */
    #[DataProvider('crossedLines')]
    public function testMarkOverTheEndOfALineHidesNoOtherLoss(array $lines, array $losses): void
    {
        $this->assertSame($losses, $this->written(new LineBlock($lines))[1]);
    }

    public function testNoBreakSpaceThatALineCommentTakesIsReportedOnce(): void
    {
        $block = new Paragraph([new Comment(CommentForm::Line, 'c'), new NonBreakingSpace()]);

        $this->assertSame(['/children/0/children/0', '/children/0/children/1'], $this->written($block)[1]);
    }

    /**
     * @return array{0: string, 1: array<string>}
     */
    private function written(Node ...$blocks): array
    {
        $result = Carve::writeWithDiagnostics(new Document(array_values($blocks)));

        return [$result->source, array_map(static fn ($entry): string => (string)$entry->path, $result->diagnostics)];
    }
}
