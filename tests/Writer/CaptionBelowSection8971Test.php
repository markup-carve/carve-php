<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a caption below a section has the reports that it has outside of it (carve#8971).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class CaptionBelowSection8971Test extends TestCase
{
    public function testTheLostIdAndTheLastBreakAreReported(): void
    {
        $caption = self::named(self::soft(), self::comment(), self::soft());

        self::assertSame([
            "| a |\n^ %% q\n",
            [
                'structure /0',
                'field /0/0/caption/0/attrs',
                'structure /0/0/caption/0/0',
                'structure /0/0/caption/0/2',
            ],
        ], self::written(self::section(self::table($caption))));
    }

    public function testACaptionThatReadsBackAsAParagraphIsReported(): void
    {
        $caption = self::paragraph(self::soft(), self::ruby(), self::soft(), self::text('b'), self::soft());

        self::assertSame([
            "| a |\n^\n  b\n",
            [
                'structure /0/caption',
                'structure /0/caption/0/0',
                'structure /0/caption/0/1',
                'structure /0/caption/0/4',
            ],
        ], self::written(self::table($caption)));
        self::assertSame([
            "| a |\n^\n  b\n",
            [
                'structure /0',
                'structure /0/0/caption',
                'structure /0/0/caption/0/0',
                'structure /0/0/caption/0/1',
                'structure /0/0/caption/0/4',
            ],
        ], self::written(self::section(self::table($caption))));
    }

    /**
     * @param array<array<string, DecodedValue>> $caption
     */
    #[DataProvider('captions')]
    public function testTheReportsAreThoseOutsideOfTheSection(array $caption): void
    {
        $item = static fn (array $block): array => [
            'type' => 'list',
            'marker' => ['kind' => 'bullet', 'char' => '-'],
            'spacing' => 'tight',
            'children' => [self::node('list_item', $block)],
        ];
        $hardBreaks = static fn (array $block): array => ['attrs' => ['classes' => ['hardbreaks']]] + self::node('div', $block);
        $holders = [
            [static fn (array $block): array => $block, '/0'],
            [static fn (array $block): array => self::node('block_quote', $block), '/0/0'],
            [static fn (array $block): array => self::node('div', $block), '/0/0'],
            [$item, '/0/0/0'],
            [$hardBreaks, '/0/0'],
        ];
        $code = ['type' => 'code_block', 'value' => "x\n", 'caption' => self::node('caption', ...$caption)];
        foreach ([self::table(...$caption), $code] as $block) {
            foreach ($holders as [$hold, $path]) {
                [$source, $losses] = self::written($hold($block));
                [$below, $belowLosses] = self::written($hold(self::section($block)));

                self::assertSame($source, $below);
                self::assertSame(self::inCaption($losses, $path), self::inCaption($belowLosses, $path . '/0'), $source);
            }
        }
    }

    /**
     * @return iterable<string, array{array<array<string, DecodedValue>>}>
     */
    public static function captions(): iterable
    {
        $hard = ['type' => 'hard_break'];
        $space = ['type' => 'non_breaking_space'];

        yield 'id' => [[self::named(self::text('b'))]];
        yield 'break behind a comment' => [[self::paragraph(self::comment(), self::soft())]];
        yield 'carriage return and a break' => [[self::named(self::text("b\r"), self::soft())]];
        yield 'small caps' => [[self::paragraph(self::node('small_caps', self::soft()), self::text('*k*'))]];
        yield 'nothing lost' => [[self::paragraph(self::text('# h'), self::node('emphasis', self::text('x'), self::soft()))]];
        yield 'two paragraphs' => [[self::paragraph(self::text('a')), self::named(self::comment(), self::text('b'))]];
        yield 'text like an attribute block' => [[self::named(self::text('b'), self::text('{#z}'))]];
        yield 'hard break behind a comment' => [[self::paragraph(self::comment(), $hard, self::text('b'))]];
        yield 'soft and hard break' => [[self::paragraph(self::text('a'), self::soft(), self::comment(), $hard, self::text('b'))]];
        yield 'line feed before a non-breaking space' => [[self::paragraph(self::text("a\nb"), $space)]];
        yield 'only a ruby without pairs' => [[self::named(self::ruby())]];
        yield 'a break and a ruby without pairs' => [[self::paragraph(self::soft(), self::ruby())]];
        yield 'a ruby without pairs in front of a paragraph' => [
            [self::paragraph(self::ruby()), self::named(self::soft(), self::text('b'))],
        ];

        yield 'breaks behind a lost paragraph' => [
            [self::named(self::text("\n")), self::paragraph(self::soft(), self::text('b'), self::soft())],
        ];

        yield 'two breaks at the end' => [[self::paragraph(self::text('b'), self::soft(), self::soft())]];
        yield 'blank line before a non-breaking space' => [[self::paragraph(self::text("b\n\nc"), $space)]];
    }

    public function testARubyWithoutPairsIsReportedAndNotTheSpanAroundIt(): void
    {
        $span = ['attrs' => ['classes' => ['s']]] + self::node('span', self::text('b'), self::ruby());
        $code = ['type' => 'code_block', 'value' => "x\n", 'caption' => self::node('caption', self::paragraph($span))];

        self::assertSame(["```\nx\n```\n^ [b]{.s}\n", ['structure /0/caption/0/0/1']], self::written($code));
        self::assertSame(
            ["```\nx\n```\n^ [b]{.s}\n", ['structure /0', 'structure /0/0/caption/0/0/1']],
            self::written(self::section($code)),
        );
    }

    public function testASpanThatHoldsOnlyARubyWithoutPairsIsNotReported(): void
    {
        $span = ['attrs' => ['classes' => ['s']]] + self::node('span', self::ruby());
        $table = self::table(self::paragraph($span, self::text('b')));

        self::assertSame(["| a |\n^ []{.s}b\n", ['structure /0/caption/0/0/0']], self::written($table));
        self::assertSame(
            ["| a |\n^ []{.s}b\n", ['structure /0', 'structure /0/0/caption/0/0/0']],
            self::written(self::section($table)),
        );
    }

    public function testACaptionWithOnlyALostFieldIsReportedWhereItReadsBackAsAParagraph(): void
    {
        $table = self::table(self::paragraph(self::text("\n"), self::text('b')));

        self::assertSame(
            ["| a |\n^\n  b\n", ['structure /0/caption', 'field /0/caption/0/0/value']],
            self::written($table),
        );
        self::assertSame(
            ["| a |\n^\n  b\n", ['structure /0', 'structure /0/0/caption', 'field /0/0/caption/0/0/value']],
            self::written(self::section($table)),
        );
    }

    public function testEachBreakAtTheEndIsReported(): void
    {
        $table = self::table(self::paragraph(self::text('b'), self::soft(), self::soft()));

        self::assertSame(["| a |\n^ b\n", ['structure /0/caption/0/1', 'structure /0/caption/0/2']], self::written($table));
    }

    public function testEachBreakAtTheEndOfALostCaptionIsReported(): void
    {
        $caption = self::paragraph(self::soft(), self::ruby(), self::soft(), self::text('b'), self::soft(), self::soft());

        self::assertSame(
            [
                "| a |\n^\n  b\n",
                [
                    'structure /0/caption',
                    'structure /0/caption/0/0',
                    'structure /0/caption/0/1',
                    'structure /0/caption/0/4',
                    'structure /0/caption/0/5',
                ],
            ],
            self::written(self::table($caption)),
        );
    }

    /**
     * @param array<array<string, DecodedValue>> $caption
     * @param string $source
     * @param array<string> $losses The losses in the caption.
     */
    #[DataProvider('captionsWithABreakAtTheEnd')]
    public function testTheBreakBehindTheLastContentIsReported(array $caption, string $source, array $losses): void
    {
        [$outside, $reports] = self::written(self::table(...$caption));
        [$below, $belowReports] = self::written(self::section(self::table(...$caption)));

        self::assertSame([$source, $source], [$outside, $below]);
        self::assertSame($losses, self::inCaption($reports, '/0'));
        self::assertSame($losses, self::inCaption($belowReports, '/0/0'));
    }

    /**
     * @return iterable<string, array{array<array<string, DecodedValue>>, string, array<string>}>
     */
    public static function captionsWithABreakAtTheEnd(): iterable
    {
        yield 'in front of a ruby without pairs' => [
            [self::paragraph(self::text('b'), self::soft(), self::ruby())],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/2'],
        ];

        yield 'in front of a blank text' => [
            [self::paragraph(self::text('b'), self::soft(), self::text(' '), self::soft())],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/3'],
        ];

        yield 'in the last of two paragraphs' => [
            [self::paragraph(self::text('b')), self::paragraph(self::text('c'), self::soft())],
            "| a |\n^ b c\n",
            ['structure /caption', 'structure /caption/1/1'],
        ];

        yield 'where nothing else in the caption has a report' => [
            [self::paragraph(self::text("\n"), self::text("b\r"), self::soft())],
            "| a |\n^\n  b\r\n",
            ['structure /caption', 'structure /caption/0/2'],
        ];

        yield 'not in the first of two paragraphs, where a line ends' => [
            [self::paragraph(self::text('b'), self::soft()), self::paragraph(self::text('c'))],
            "| a |\n^ b\n  c\n",
            ['structure /caption'],
        ];

        yield 'in front of a paragraph that writes nothing' => [
            [self::paragraph(self::text('b'), self::soft()), self::paragraph(self::soft())],
            "| a |\n^ b\n",
            ['structure /caption', 'structure /caption/0/1', 'structure /caption/1/0'],
        ];

        yield 'not in front of a code block, where a line ends' => [
            [self::paragraph(self::text('b'), self::soft()), ['type' => 'code_block', 'value' => "x\n"]],
            "| a |\n^ b\n  x\n",
            ['structure /caption', 'structure /caption/1'],
        ];

        $image = self::paragraph(['type' => 'image', 'src' => 'a', 'alt' => 'a'], self::soft());

        yield 'not between an image and its caption, where a line ends' => [
            [['role' => 'image', 'caption' => self::node('caption', self::paragraph(self::text('z')))] + $image],
            "| a |\n^ ![a](a)\n  z\n",
            ['field /caption/0/role', 'structure /caption/0/caption', 'structure /caption/0/caption/0'],
        ];

        yield 'in front of a line feed' => [
            [self::paragraph(self::text('b'), self::soft(), self::text("\n"))],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'field /caption/0/2/value'],
        ];

        yield 'in front of a paragraph with only a line feed' => [
            [self::paragraph(self::text('b'), self::soft()), self::paragraph(self::text("\n"))],
            "| a |\n^ b\n",
            ['structure /caption', 'structure /caption/0/1'],
        ];

        yield 'in front of an emphasis without content' => [
            [self::paragraph(self::text('b'), self::soft(), self::node('emphasis'), self::soft())],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/2', 'structure /caption/0/3'],
        ];

        yield 'in front of an emphasis with an empty text' => [
            [self::paragraph(self::text('b'), self::soft(), self::node('emphasis', self::text('')), self::soft())],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/2', 'structure /caption/0/3'],
        ];

        yield 'in front of an emphasis around an empty one' => [
            [self::paragraph(self::text('b'), self::soft(), self::node('emphasis', self::node('strong')), self::soft())],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/2', 'structure /caption/0/3'],
        ];

        $heading = self::node('heading', self::text('b'), self::soft(), self::soft(), self::ruby());

        yield 'in a heading' => [
            [['level' => 2] + $heading],
            "| a |\n^ b\n",
            ['structure /caption/0', 'structure /caption/0/1', 'structure /caption/0/2', 'structure /caption/0/3'],
        ];

        yield 'in the last paragraph of a quote' => [
            [self::node('block_quote', self::paragraph(self::text('b')), self::paragraph(self::text('c'), self::soft(), self::soft()))],
            "| a |\n^ b c\n",
            [
                'structure /caption/0',
                'structure /caption/0/0',
                'structure /caption/0/1',
                'structure /caption/0/1/1',
                'structure /caption/0/1/2',
            ],
        ];

        $quote = self::node('block_quote', self::paragraph(self::text('z'), self::soft()));

        yield 'not in a quote with a caption of its own, where a line ends' => [
            [['caption' => self::node('caption', self::paragraph(self::text('q')))] + $quote],
            "| a |\n^ z\n  q\n",
            ['structure /caption/0', 'structure /caption/0/0', 'structure /caption/0/caption', 'structure /caption/0/caption/0'],
        ];

        yield 'in front of small caps around a break' => [
            [self::paragraph(self::text('b'), self::soft(), self::node('small_caps', self::soft()))],
            "| a |\n^ b\n",
            ['structure /caption/0/1', 'structure /caption/0/2', 'structure /caption/0/2/0'],
        ];

        yield 'not one by one in a caption that writes nothing' => [
            [self::paragraph(self::soft(), self::soft())],
            "| a |\n",
            ['structure /caption'],
        ];

        $link = ['type' => 'link', 'href' => 'u v', 'children' => []];

        yield 'not in front of a link without content that reads as text' => [
            [self::paragraph(self::text('b'), self::soft(), $link)],
            "| a |\n^ b\n  [](u v)\n",
            ['structure /caption/0/2'],
        ];
    }

    public function testATextThatReadsAsACommentOnlyInTheSectionKeepsItsBackslash(): void
    {
        $table = self::table(self::paragraph(self::text("b\r"), self::soft(), self::text('%% x')));
        [$source, $losses] = self::written(self::section($table));

        self::assertSame("| a |\n^ b\r\n  \\%% x\n", $source);
        self::assertSame(['structure /0', 'field /0/0/caption/0/0/value'], $losses);
    }

    public function testEachCaptionIsReportedAtItsOwnPlace(): void
    {
        self::assertSame(
            ['structure /0', 'field /0/0/caption/0/attrs', 'structure /0/2', 'field /0/2/0/caption/0/0/value'],
            self::written(self::section(
                self::table(self::named(self::text('b'))),
                self::table(self::paragraph(self::text('c'))),
                self::section(self::table(self::paragraph(self::text("d\r")))),
            ))[1],
        );
    }

    public function testEachSectionAroundTheCaptionIsReported(): void
    {
        self::assertSame(
            ['structure /0', 'structure /0/0', 'field /0/0/0/caption/0/0/value'],
            self::written(self::section(self::section(self::table(self::paragraph(self::text("a\r"))))))[1],
        );
    }

    public function testASectionBehindAnotherBlockAroundTheCaptionIsReported(): void
    {
        $div = self::node('div', self::table(self::paragraph(self::text("a\r"))));

        self::assertSame(
            ['structure /0', 'structure /0/0', 'field /0/0/0/0/caption/0/0/value'],
            self::written(self::section(self::section($div)))[1],
        );
    }

    public function testTheCaptionOfAnImageThatReadsBackAsTextIsReported(): void
    {
        $image = ['role' => 'image', 'caption' => self::node('caption', self::paragraph(self::text("\n"), self::text('x')))]
            + self::paragraph(['type' => 'image', 'src' => 'a', 'alt' => 'a']);

        self::assertSame(
            ["![a](a)\n^\n  x\n", ['field /0/role', 'structure /0/caption', 'field /0/caption/0/0/value']],
            self::written($image),
        );
        self::assertSame(
            ["![a](a)\n^\n  x\n", ['structure /0', 'structure /0/0/caption', 'field /0/0/caption/0/0/value']],
            self::written(self::section($image)),
        );
    }

    public function testAParagraphLikeAnImageWithABareMarkIsNotTakenForAnother(): void
    {
        $picture = ['type' => 'image', 'src' => 'a', 'alt' => 'a'];
        $image = static function (array ...$content) use ($picture): array {
            $caption = self::node('caption', self::paragraph(...$content));

            return ['role' => 'image', 'caption' => $caption] + self::paragraph($picture);
        };
        $split = self::paragraph($picture, self::soft(), self::text('^'), self::text('z'));
        $bare = self::paragraph($picture, self::soft(), self::ruby(), self::text('^'));

        self::assertSame(
            ["![a](a)\n^z\n\n![a](a)\n^ k\r\n\n![a](a)\n^\n", ['field /1/caption/0/0/value', 'structure /2/2']],
            self::write([$split, $image(self::text("k\r")), $bare]),
        );
        self::assertSame(
            ['structure /0/2', 'field /1/role', 'structure /1/caption', 'field /1/caption/0/0/value'],
            self::write([$bare, $image(self::text("\n"), self::text('x'))])[1],
        );
    }

    public function testARubyInACaptionThatIsWrittenOtherwiseAloneKeepsItsReport(): void
    {
        $table = self::table(self::paragraph(self::ruby(), self::soft(), self::text('%% x')));

        self::assertSame(
            ["| a |\n^\n  \\%% x\n", ['structure /0', 'structure /0/0/caption', 'structure /0/0/caption/0/0']],
            self::written(self::section($table)),
        );
    }

    public function testCaptionsWithTheSameLongDefinitionAreAllReported(): void
    {
        $url = str_repeat('u', 10000);
        $link = ['type' => 'link', 'href' => $url, 'key' => 'r', 'namespace' => 'link', 'refForm' => 'full'];
        $link['children'] = [self::text('k')];
        $table = self::table(self::paragraph($link, self::text("b\r")));
        $definition = ['type' => 'link_reference_definition', 'key' => 'r', 'namespace' => 'link', 'href' => $url];

        self::assertCount(91, self::write([self::section(...array_fill(0, 90, $table)), $definition])[1]);
    }

    public function testACaptionInTheFallbackOfAnExtensionIsReported(): void
    {
        $table = self::table(self::named(self::text("b\r"), self::soft()));
        $extension = ['type' => 'block_extension', 'name' => 'x.y', 'version' => '1', 'children' => [], 'fallback' => [$table]];
        $declared = ['extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]]];

        self::assertSame([
            "| a |\n^ b\r\n",
            [
                'structure /0',
                'field /0/fallback/0/caption/0/attrs',
                'field /0/fallback/0/caption/0/0/value',
                'structure /0/fallback/0/caption/0/1',
            ],
        ], self::write([$extension], $declared));
    }

    public function testAReferenceInTheCaptionKeepsItsDefinition(): void
    {
        $link = ['type' => 'link', 'href' => 'u', 'key' => 'r', 'namespace' => 'link', 'refForm' => 'full'];
        $link['children'] = [self::text('k')];
        $note = ['type' => 'footnote_ref', 'key' => 'n', 'namespace' => 'footnote'];
        $caption = self::named($link, $note, self::text("b\r"), self::soft());
        $definitions = [
            ['type' => 'link_reference_definition', 'key' => 'r', 'namespace' => 'link', 'href' => 'u'],
            ['type' => 'footnote', 'key' => 'n', 'namespace' => 'footnote', 'children' => [self::paragraph(self::text('w'))]],
        ];

        self::assertSame([
            "| a |\n^ [k][r][^n]b\r\n\n[r]: u\n\n[^n]: w\n",
            [
                'structure /0',
                'field /0/0/caption/0/attrs',
                'field /0/0/caption/0/2/value',
                'structure /0/0/caption/0/3',
            ],
        ], self::write([self::section(self::table($caption)), ...$definitions]));
    }

    public function testACaptionWithoutALossHasNoReport(): void
    {
        $caption = self::paragraph(self::text('b'), self::node('strong', self::text('c')));

        self::assertSame(["| a |\n^ b{*c*}\n", ['structure /0']], self::written(self::section(self::table($caption))));
    }

    /**
     * @param array<string, DecodedValue> $block
     *
     * @return array{string, array<string>} The source, and the code and path of each loss without `children`.
     */
    private static function written(array $block): array
    {
        return self::write([$block]);
    }

    /**
     * @param array<array<string, DecodedValue>> $blocks
     * @param array<string, DecodedValue> $fields
     *
     * @return array{string, array<string>}
     */
    private static function write(array $blocks, array $fields = []): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks] + $fields;
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        $losses = array_map(
            static fn (Diagnostic $entry): string => strstr($entry->code->value, '-', true) . ' '
                . str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        );

        return [$written->source, $losses];
    }

    /**
     * @param array<string> $losses
     * @param string $path The path of the block with the caption.
     *
     * @return array<string> The losses in the caption, from the block on.
     */
    private static function inCaption(array $losses, string $path): array
    {
        $found = array_filter($losses, static fn (string $loss): bool => str_contains($loss, ' ' . $path . '/caption'));

        return array_map(static fn (string $loss): string => str_replace(' ' . $path, ' ', $loss), array_values($found));
    }

    /**
     * @param string $type
     * @param array<string, DecodedValue> ...$children
     *
     * @return array<string, DecodedValue>
     */
    private static function node(string $type, array ...$children): array
    {
        return ['type' => $type, 'children' => $children];
    }

    /**
     * @param array<string, DecodedValue> ...$children
     *
     * @return array<string, DecodedValue>
     */
    private static function section(array ...$children): array
    {
        return self::node('section', ...$children);
    }

    /**
     * @param array<string, DecodedValue> ...$caption
     *
     * @return array<string, DecodedValue>
     */
    private static function table(array ...$caption): array
    {
        $cell = ['header' => false] + self::node('table_cell', self::node('cell_paragraph', self::text('a')));

        return [
            'columns' => [['type' => 'table_column']],
            'caption' => self::node('caption', ...$caption),
        ] + self::node('table', self::node('table_body', self::node('table_row', $cell)));
    }

    /**
     * @param array<string, DecodedValue> ...$children
     *
     * @return array<string, DecodedValue>
     */
    private static function paragraph(array ...$children): array
    {
        return self::node('paragraph', ...$children);
    }

    /**
     * @param array<string, DecodedValue> ...$children
     *
     * @return array<string, DecodedValue>
     */
    private static function named(array ...$children): array
    {
        return ['attrs' => ['id' => 'x']] + self::paragraph(...$children);
    }

    /**
     * @return array<string, DecodedValue>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, DecodedValue>
     */
    private static function soft(): array
    {
        return ['type' => 'soft_break'];
    }

    /**
     * @return array<string, DecodedValue>
     */
    private static function ruby(): array
    {
        return ['type' => 'ruby', 'pairs' => []];
    }

    /**
     * @return array<string, DecodedValue>
     */
    private static function comment(): array
    {
        return ['type' => 'comment', 'form' => 'line', 'value' => 'q'];
    }
}
