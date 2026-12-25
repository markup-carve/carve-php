<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (markup-carve/carve#8757): the plain fallback reads each block, title, caption and cell alone in a container
 * of its kind, and pairs the backtick runs of a table row.
 */
final class PlainFallbackBlocks8757Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function markers(): iterable
    {
        yield 'bullet' => ['- x'];
        yield 'ordered' => ['1. x'];
        yield 'automatic' => ['. x'];
    }

    #[DataProvider('markers')]
    public function testEscapesAMarkerLineBelowAParagraph(string $marker): void
    {
        $blocks = [self::lines('intro', '```', '%%%', $marker), self::strong()];
        $items = array_map(static fn (array $block): array => ['type' => 'list_item', 'children' => [$block]], $blocks);
        self::written(self::bullets(...$items));
        $entries = [];
        foreach ($blocks as $block) {
            $entries[] = ['type' => 'definition_term', 'children' => [self::text('t')]];
            $entries[] = ['type' => 'definition_description', 'children' => [$block]];
        }
        self::written(['type' => 'definition_list', 'children' => $entries]);
        self::written(
            [

                'type' => 'paragraph',
                'children' => [
                    self::text('a'), ['type' => 'footnote_ref', 'key' => 'n', 'namespace' => 'footnote', 'number' => 1],
                ],
            ],
            ['type' => 'footnote', 'key' => 'n', 'namespace' => 'footnote', 'children' => array_reverse($blocks)],
        );
    }

    public function testKeepsTheTitleOfABlockThatAParagraphWouldClose(): void
    {
        $source = self::written([
            'type' => 'admonition',
            'kind' => 'note',
            'title' => [self::text('hi! (t)')], 'children' => [
                self::lines('</#a> </#b> </#c>'), self::lines(':::', 'intro'), self::lines('b!'),
            ],
        ]);

        self::assertStringContainsString('hi! (t)', $source);
        self::assertStringContainsString("\nb!\n", $source);
    }

    public function testKeepsTheEntriesBesideATermThatSplits(): void
    {
        $source = self::written([

            'type' => 'definition_list',
            'children' => [
                self::term(self::lines('Hi!')), self::description('</#a> </#b> </#c>'),
                self::term(self::lines('x', '***', '***')), self::description('d!'),
                self::term(self::lines('Ho!')), self::description('e!'),
            ],
        ]);

        foreach (['Hi!', 'd!', 'Ho!', 'e!'] as $kept) {
            self::assertStringContainsString($kept, $source);
        }
    }

    public function testEscapesAMarkerLineBelowATermInAnItem(): void
    {
        $list = [

            'type' => 'definition_list',
            'children' => [
                self::term(self::strong()), self::description('hi!'),
                self::term(self::lines('intro', '```', '%%%', '. x')), self::description('hi!'),
            ],
        ];

        self::assertStringContainsString(': hi!', self::written(self::bullets(['type' => 'list_item', 'children' => [$list]])));
    }

    public function testKeepsTheLinesOfALineBlockBehindOneThatWouldCloseIt(): void
    {
        $lines = array_map(
            static fn (string $line): array => ['type' => 'line', 'children' => [self::text($line)]],
            ['intro', '%%%', ':::', '```', 'b!', '</#a> </#b> </#c>'],
        );

        self::assertStringContainsString("\nb!\n", self::written(['type' => 'line_block', 'children' => $lines]));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function repaired(): iterable
    {
        yield 'a lazy comment in a nested line block' => ["> ::: |\n> hi!\n%% lazy\n> <\\----\n> :::\n", ['> hi!']];
        yield 'the first paragraph of a task item' => ["- [ ] [x] hi!\n- <\\----\n", ['- [ ] [x] hi!']];
        yield 'two backtick runs of a row beside a tag' => ["|\\``|``</\\#a>|\n", []];
        yield 'two backtick runs of a row beside a dash' => ["|\\``|<-\\-``|\n", []];
        yield 'such a row in a quote' => ["> hi!\n>\n> |\\``|<-\\-``|\n>\n> ho!\n", ['> hi!', '> ho!']];
        yield 'such a row with a caption' => ["| \\`\\` | \\`\\`</\\#a> | \\` | \\` |\n^ cap!\n", ['^ cap!']];
        yield 'such a row before a code span' => ["| \\`\\` | <-\\-\\`\\` | \\`\\` | \\`\\` | `x`! |\n", ['`x`!']];
        yield 'such a row above a continuation line' => ["| a\\ | \\`` | <-\\-`` |\n+ x` | | |\n", []];
    }

    /**
     * @param string $source
     * @param list<string> $kept
     */
    #[DataProvider('repaired')]
    public function testRepairsWithoutALoss(string $source, array $kept): void
    {
        $written = self::checked(Carve::parse($source));

        self::assertSame($written, Carve::format($written));
        foreach ($kept as $text) {
            self::assertStringContainsString($text, $written);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unpaired(): iterable
    {
        yield 'in a quote' => ['> | \\`\\` | \\`\\` | \\$`%% | ]_$${^x y^}{~](~} |' . "\n"];
        yield 'beside a code span' => ['| $\\` | \\`{_$$_}\\` | -\\-->_ | /{%$`](u)/ |' . "\n"];
    }

    #[DataProvider('unpaired')]
    public function testEscapesNoBacktickRunThatNothingInItsRowCloses(string $source): void
    {
        self::assertSame($source, Carve::write(Carve::parse($source)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writtenLines(): iterable
    {
        yield 'behind a hard break' => ["| a\\ | b |\n+ hi!\\`` | <-\\-`` |\n"];
        yield 'before a hard break at the end' => ["| z | b |\n+ hi!\\`` | <-\\-``\\ |\n"];
        yield 'on a later continuation row' => ["| a | b |\n+ | c |\n+ hi!\\`` | <-\\-`` |\n"];
    }

    #[DataProvider('writtenLines')]
    public function testPairsTheBacktickRunsOfAWrittenLine(string $source): void
    {
        $parsed = Carve::parseWithLayout($source, null, false);

        self::assertStringContainsString('hi!', self::checked($parsed->tree, new Layout($parsed->layout->nodes)));
    }

    public function testKeepsAHealthyCellAsAuthoredWithAndWithoutPositions(): void
    {
        $source = "| \\----> |\n+ x |\n| \\*a* *a |\n";
        foreach ([true, false] as $positions) {
            $parsed = Carve::parseWithLayout($source, null, $positions);
            self::assertSame($source, Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout)->source);
        }
    }

    public function testKeepsTheHealthyCellsOfATableWithALineBreak(): void
    {
        $row = [

            'type' => 'table_row',
            'children' => [
                self::cell(self::text('*}*}')),
                self::cell(self::text('</#a> </#b> </#c>'), ['type' => 'hard_break'], self::text('$$')),
            ],
        ];
        $source = self::written([

            'type' => 'table',
            'columns' => [
                [
                    'type' => 'table_column',
                ], ['type' => 'table_column'],
            ],
            'children' => [
                ['type' => 'table_body', 'children' => [$row]],
            ],
        ]);

        self::assertMatchesRegularExpression('/^\| \\\\?\*}\*} \|/', $source);
    }

    /**
     * C2-B-169: the backtick of a link target opens a code span that a later single backtick of the row would close.
     */
    public function testKeepsARowWithABacktickInALinkTarget(): void
    {
        $rows = [
            '| | \\`a\\`\\`\\`\\\\`|` |',
            '| [:x: \\`\\<-\\`a](http://a`b) \\`````\\</\\#b>[# h`a b`%%. r[:`c`](/`) | _`<x y |',
            '^ -',
        ];

        self::checked(Carve::parse(implode("\n", $rows) . "\n"));
    }

    /**
     * C2-B-169, C2-W-166: each row reads back, and a second format keeps it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function provideFixedBackticks(): iterable
    {
        yield 'a later cell would close the target, so its own cell does' => [
            '| [b](u``) \\`` \\`` <\\---- | \\``` \\`` |',
            '| [b](u``) \\`\\` \\`` \\<\\---- | \\`` \\` |',
        ];

        yield 'the key of a collapsed reference takes no escape' => [
            '| \\`\\` | <\\---- \\`\\` | [a`][] \\`` <-\\- |',
            '| \\`\\` | \\<\\---- \\`\\` | [a`][] \\`` \\<\\-\\- |',
        ];

        yield 'the key of a full reference takes no escape' => [
            '| \\`\\` | <\\---- \\`\\` | [x][a`] \\`` <-\\- |',
            '| \\`\\` | \\<\\---- \\`\\` | [x][a`] \\`\\` \\<\\-\\- |',
        ];

        yield 'a cell beside the target stays as it is' => [
            '| hi! | [a](u`) | \\`` <\\---- |',
            '| hi! | [a](u`) | \\`` \\<\\---- |',
        ];

        yield 'a single backtick closes in either spelling' => [
            implode("\n", [
                '| hi! [\\`][a] \\`\\` <\\---- | ``x`y`` [\\`][a] | [a](u`) |',
                '| hi! a \\_a | \\``` [a](u`) <-\\- hi! | [a][] \\` *a hi! |',
                '',
                '[a]: /u',
            ]),
            implode("\n", [
                '| hi\\! [\\`][a] \\`\\` \\<\\---- | ``x`y`` [\\`][a] | [a](u`) |',
                '| hi! a _a | ``` [a](u`) \\<-\\- hi! \\| [a][] ` *a hi! |',
                '',
                '[a]: /u',
            ]),
        ];
    }

    #[DataProvider('provideFixedBackticks')]
    public function testKeepsWhatStandsBesideAnUnescapableText(string $source, string $expected): void
    {
        $written = self::checked(Carve::parse($source . "\n"));

        self::assertSame($expected . "\n", $written);
        self::assertSame($written, Carve::format($written));
    }

    public function testRespellsVeryManyBackticksBesideATarget(): void
    {
        $tree = Carve::parse('| ' . str_repeat('x\\` ', 20_000) . "[a](u`) | `c` | <\\---- |\n");

        self::assertSame([], Carve::writeWithDiagnostics($tree)->diagnostics);
    }

    /**
     * C2-W-069: a mark that starts a text behind a code span can open, so the strong node around it takes braces.
     */
    public function testBracesASpanWhoseTextStartsWithItsMarkBehindACodeSpan(): void
    {
        $code = ['type' => 'code', 'value' => 'x'];
        $strong = ['type' => 'strong', 'children' => [$code, self::text('*} `w')]];
        $link = ['type' => 'link', 'href' => 'u', 'children' => [$strong]];

        self::assertSame("{*`x`\\*} `w*}\n", self::written(['type' => 'paragraph', 'children' => [$strong]]));
        self::assertSame("[{*`x`\\*} \\`w*}](u)`x`\n", self::written(['type' => 'paragraph', 'children' => [$link, $code]]));
    }

    public function testRepairsARowWithVeryManyBackticks(): void
    {
        $tree = Carve::parse('| ' . str_repeat('x\\`', 20_000) . " | \\`` | <-\\-`` |\n");

        self::assertSame([], Carve::writeWithDiagnostics($tree)->diagnostics);
    }

    /**
     * @param array<string, mixed> ...$children
     */
    private static function written(array ...$children): string
    {
        $written = self::checked(Carve::decodeTree(json_encode(
            ['type' => 'document', 'astVersion' => '3.0', 'srcByteLength' => 0, 'children' => $children],
            JSON_THROW_ON_ERROR,
        )));
        self::assertSame($written, Carve::format($written));

        return $written;
    }

    private static function checked(Document $tree, ?Layout $layout = null): string
    {
        $written = Carve::writeWithDiagnostics($tree, null, $layout);
        self::assertSame([], $written->diagnostics);
        self::assertTrue(TreeEquality::equal(self::encoded($tree), self::encoded(Carve::parse($written->source))));

        return $written->source;
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(Document $tree): array
    {
        return json_decode(Carve::encodeTree($tree), true, 4096, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{type: string, value: string}
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function lines(string ...$lines): array
    {
        $children = [];
        foreach ($lines as $line) {
            array_push($children, ['type' => 'soft_break'], self::text($line));
        }

        return ['type' => 'paragraph', 'children' => array_slice($children, 1)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function strong(): array
    {
        $strong = ['type' => 'strong', 'children' => [self::text('</#h>a')]];

        return ['type' => 'paragraph', 'children' => [['type' => 'emphasis', 'children' => [$strong]], self::text(' b')]];
    }

    /**
     * @param array<string, mixed> $paragraph
     *
     * @return array<string, mixed>
     */
    private static function term(array $paragraph): array
    {
        return ['type' => 'definition_term'] + $paragraph;
    }

    /**
     * @return array<string, mixed>
     */
    private static function description(string $line): array
    {
        return ['type' => 'definition_description', 'children' => [self::lines($line)]];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function cell(array ...$children): array
    {
        return ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $children]]];
    }

    /**
     * @param array<string, mixed> ...$items
     *
     * @return array<string, mixed>
     */
    private static function bullets(array ...$items): array
    {
        return ['type' => 'list', 'marker' => ['kind' => 'bullet', 'char' => '-'], 'spacing' => 'tight', 'children' => $items];
    }
}
