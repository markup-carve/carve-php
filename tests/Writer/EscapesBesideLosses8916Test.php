<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-002, C2-W-117: a loss that no spelling avoids is reported, and the texts beside it still take their escapes.
 */
final class EscapesBesideLosses8916Test extends TestCase
{
    /**
     * @var array
     */
    private const SOFT_BREAK = ['type' => 'soft_break'];

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheTextReadsBack(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
        $this->assertStringNotContainsString('smart_punctuation', Carve::encodeTree(Carve::parse($written->source)));
        $this->assertStringContainsString('&lt;===&gt;', Carve::render($written->source));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $arrow = self::paragraph('<===>');
        $ended = ['type' => 'paragraph', 'children' => [self::text('<===>'), self::SOFT_BREAK]];
        $empty = ['type' => 'paragraph', 'children' => []];
        $link = self::paragraph('[z](u)');
        $quote = static fn (array ...$blocks): array => ['type' => 'block_quote', 'children' => $blocks];

        yield 'CR at the end of a block' => [
            [$quote(self::paragraph("a\r"), $arrow)],
            "> a\r\n>\n> \\<\\=\\=\\=\\>\n",
            ['field-unspellable /children/0/children/0/children/0/value'],
        ];

        yield 'soft break behind a text with escapes' => [
            [$link, $ended],
            "\\[z](u)\n\n\\<\\=\\=\\=\\>\n",
            ['structure-unspellable /children/1/children/1'],
        ];

        yield 'soft break in front of a text with escapes' => [
            [$ended, $link],
            "\\<\\=\\=\\=\\>\n\n\\[z](u)\n",
            ['structure-unspellable /children/0/children/1'],
        ];

        yield 'soft break alone' => [[$ended], "\\<\\=\\==>\n", ['structure-unspellable /children/0/children/1']];
        yield 'empty paragraph' => [[$quote($empty, $arrow)], "> \\<\\=\\==>\n", ['structure-unspellable /children/0/children/0']];
        yield 'empty paragraph beside a text with escapes' => [
            [$quote($empty, $arrow), $link],
            "> \\<\\=\\=\\=\\>\n\n\\[z](u)\n",
            ['structure-unspellable /children/0/children/0'],
        ];

        yield 'split text that ends in a CR' => [
            [
                [
                    'type' => 'div',
                    'groupLabel' => 'a]b',
                    'children' => [
                        self::paragraph('^[n]'),
                        [

                            'type' => 'paragraph',
                            'children' => [
                                self::text('<===>'), self::SOFT_BREAK, self::text('%% c'), self::text("-->\r"),
                            ],
                        ],
                    ],
                ],
                $link,
            ],
            ":::\n^\\[n]\n\n\\<\\=\\=\\=\\>\n\\%\\% c\\-\\-\\>\r\n:::\n\n\\[z](u)\n",
            ['field-unspellable /children/0/groupLabel', 'field-unspellable /children/0/children/1/children/3/value'],
        ];

        // A block that reads back bare takes no escape.
        yield 'lost label and spacing' => [
            [
                ['type' => 'div', 'groupLabel' => 'a]b', 'children' => [$arrow, self::paragraph('a, (b).')]],
                [
                    'type' => 'list',
                    'marker' => ['kind' => 'bullet', 'char' => '-'],
                    'spacing' => 'loose',
                    'children' => [['type' => 'list_item', 'children' => [$ended]]],
                ],
                $link,
            ],
            ":::\n\\<\\=\\=\\=\\>\n\na, (b).\n:::\n\n- \\<\\=\\=\\=\\>\n\n\\[z](u)\n",
            [
                'field-unspellable /children/0/groupLabel',
                'field-unspellable /children/1/spacing',
                'structure-unspellable /children/1/children/0/children/0/children/1',
            ],
        ];
    }

    /**
     * Two dashes lost to a longer one hide no arrow that the tree does not have.
     */
    public function testALostSignDoesNotMakeUpForANewOne(): void
    {
        $dash = ['type' => 'smart_punctuation', 'kind' => 'en_dash', 'glyph' => '–', 'source' => '--'];
        $dashes = ['type' => 'paragraph', 'children' => [$dash, $dash, $dash]];
        $quote = ['type' => 'block_quote', 'children' => [$dashes, self::paragraph('<===>')]];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$quote]]));

        $this->assertStringContainsString('&lt;===&gt;', Carve::render(Carve::writeWithDiagnostics($tree)->source));
    }

    /**
     * The reports are those of the same tree with a plain word for the arrow.
     */
    public function testTheReportsAreThoseOfAPlainWord(): void
    {
        $lead = ['type' => 'paragraph', 'children' => [self::SOFT_BREAK, self::text('| a |')]];
        $middle = ['type' => 'paragraph', 'children' => [self::text(' a'), self::SOFT_BREAK, self::text(' b')]];
        $reports = [];
        foreach (['<===>', 'word'] as $value) {
            $quote = ['type' => 'block_quote', 'children' => [$lead, $middle, self::paragraph($value)]];
            $tree = Carve::decodeTree((string)json_encode([
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [$quote, self::paragraph('[z](u)')],
            ]));
            $written = Carve::writeWithDiagnostics($tree);
            $this->assertStringNotContainsString('smart_punctuation', Carve::encodeTree(Carve::parse($written->source)));
            $reports[] = array_map(
                static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
                $written->diagnostics,
            );
        }

        $this->assertSame($reports[1], $reports[0]);
        $this->assertNotSame([], $reports[0]);
    }

    /**
     * The comment takes in the arrow of the tree, and the text must not read back as another one in its place.
     */
    public function testALostArrowDoesNotHideANewOne(): void
    {
        $line = [
            'type' => 'paragraph',
            'children' => [
                self::text('<===>'),
                ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                ['type' => 'smart_punctuation', 'kind' => 'rightwards_double_arrow', 'glyph' => '⇒', 'source' => '==>'],
            ],
        ];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$line]]));

        $this->assertStringContainsString('&lt;===&gt;', Carve::render(Carve::writeWithDiagnostics($tree)->source));
    }

    /**
     * The arrow that the text reads back as makes up for the lost one in the count of nodes.
     */
    public function testAnArrowInPlaceOfALostOneIsNoNearerRead(): void
    {
        $arrow = ['type' => 'smart_punctuation', 'kind' => 'rightwards_double_arrow', 'glyph' => '⇒', 'source' => '==>'];
        $written = [];
        foreach (['<===>', 'word'] as $value) {
            $line = [
                'type' => 'paragraph',
                'children' => [
                    [
                        'type' => 'superscript',
                        'children' => [self::text($value), ['type' => 'comment', 'form' => 'line', 'value' => 'x']],
                    ],
                    ['type' => 'strong', 'children' => [$arrow]],
                ],
            ];
            $written[] = Carve::writeWithDiagnostics(Carve::decodeTree(
                (string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$line]]),
            ));
        }
        $reports = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written[0]->diagnostics,
        );

        $this->assertSame("{^\\<\\=\\=\\=\\> %% x^}*==>*\n", $written[0]->source);
        $this->assertSame(
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written[1]->diagnostics),
            $reports,
        );
        $this->assertContains('structure-unspellable /children/0/children/1/children/0', $reports);
    }

    /**
     * The read before the repair tells which texts had moved: the repaired text is reported no more.
     */
    public function testARepairedTextIsNotReported(): void
    {
        $quote = [
            'type' => 'block_quote',
            'children' => [
                ['type' => 'paragraph', 'children' => [self::text('<===>'), ['type' => 'code', 'value' => 'c']]],
                [
                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'emphasis',
                            'children' => [['type' => 'comment', 'form' => 'line', 'value' => 'x'], self::text('_a')],
                        ],
                    ],
                ],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            (string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$quote]]),
        ));

        $this->assertStringStartsWith("> \\<\\=\\=\\=\\>`c`\n", $written->source);
        $this->assertSame(
            [
                'structure-unspellable /children/0/children/1/children/0',
                'field-unspellable /children/0/children/1/children/0/children/0/value',
                'field-unspellable /children/0/children/1/children/0/children/1/value',
            ],
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * A repair that joins the text to the signs behind it loses those, so it is no nearer.
     */
    public function testARepairThatLosesWrittenSignsIsNotTaken(): void
    {
        $arrow = ['type' => 'smart_punctuation', 'kind' => 'rightwards_double_arrow', 'glyph' => '⇒', 'source' => '==>'];
        $atLeast = ['type' => 'smart_punctuation', 'kind' => 'greater_than_or_equal', 'glyph' => '≥', 'source' => '>='];
        $quote = ['type' => 'smart_punctuation', 'kind' => 'right_double_quote', 'glyph' => '”', 'source' => '"'];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'x'];
        $joined = [

            'type' => 'paragraph',
            'children' => [
                [
                    'type' => 'superscript',
                    'children' => [
                        self::text('<===>'),
                        $atLeast,
                        $quote,
                        self::text('abc'),
                        $comment,
                    ],
                ],
            ],
        ];
        $lost = [

            'type' => 'paragraph',
            'children' => [
                ['type' => 'superscript', 'children' => [self::text('<===>'), $comment]],
                ['type' => 'strong', 'children' => [$arrow]],
            ],
        ];
        foreach ([[$joined], [$lost, $joined]] as $blocks) {
            $written = Carve::writeWithDiagnostics(Carve::decodeTree(
                (string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]),
            ));

            $this->assertStringContainsString('≥”abc', Carve::render($written->source));
        }
    }

    /**
     * The text also holds the source of the written sign: in part of its own arrow, or as a copy that reads back as text.
     */
    #[TestWith(['<===>', 'less_than_or_equal', '≤', '<='])]
    #[TestWith(['>= <===>', 'greater_than_or_equal', '≥', '>='])]
    #[TestWith(['==> <===>', 'rightwards_double_arrow', '⇒', '==>'])]
    public function testAWrittenSignIsKeptBesideATextWithItsSource(string $text, string $kind, string $glyph, string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'superscript',
                            'children' => [
                                self::text($text),
                                ['type' => 'smart_punctuation', 'kind' => $kind, 'glyph' => $glyph, 'source' => $source],
                                ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                            ],
                        ],
                    ],
                ],
            ],
        ])));

        $this->assertStringEndsWith($glyph . '</p>', Carve::render($written->source));
    }

    /**
     * C2-W-002, C2-W-117: a text in front of a sign takes its escapes too, as it reads back as one text with that sign
     * otherwise (carve#8967, CC-9538). A sign that no spelling keeps there is reported, and only that one.
     *
     * @param array<array<string, mixed>> $inlines
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('joinedSigns')]
    public function testASignBehindATextReadsBackOrIsReported(array $inlines, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $inlines]],
        ])));

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function joinedSigns(): iterable
    {
        $arrow = ['type' => 'smart_punctuation', 'kind' => 'rightwards_double_arrow', 'glyph' => '⇒', 'source' => '==>'];
        $unequal = ['type' => 'smart_punctuation', 'kind' => 'not_equal', 'glyph' => '≠', 'source' => '!='];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'x'];
        $strong = static fn (array ...$children): array => ['type' => 'strong', 'children' => $children];
        $superscript = static fn (array ...$children): array => ['type' => 'superscript', 'children' => $children];
        $lost = ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/1'];

        yield 'arrow that the text takes' => [
            [$comment, $superscript(self::SOFT_BREAK, self::text('!=='), $arrow)],
            "%% x{^\n\\!\\=\\===>^}\n",
            $lost,
        ];

        yield 'arrow behind a word' => [
            [$comment, $superscript(self::SOFT_BREAK, self::text('a'), $arrow)],
            "%% x{^\na==>^}\n",
            $lost,
        ];

        yield 'sign that no spelling keeps' => [
            [$strong(self::text('=='), $unequal, $comment)],
            "{*==!= %% x*}\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1',
                'field-unspellable /children/0/children/0/children/2/value',
            ],
        ];

        yield 'one lost sign of two' => [
            [$unequal, $strong($unequal, self::text('=='), $unequal, $comment)],
            "!={*!=\\==!= %% x*}\n",
            [
                'structure-unspellable /children/0/children/1',
                'structure-unspellable /children/0/children/1/children/2',
                'field-unspellable /children/0/children/1/children/3/value',
            ],
        ];

        yield 'sign that reads back as another one with the mark in front of it' => [
            [['type' => 'highlight', 'children' => [$arrow, $comment]]],
            "{===> %% x=}\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/0',
                'field-unspellable /children/0/children/0/children/1/value',
            ],
        ];

        yield 'lost sign with attributes' => [
            [$strong(self::text('<'), $unequal + ['attrs' => ['classes' => ['k']]], $comment)],
            "*<!= %% x*\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1',
                'field-unspellable /children/0/children/0/children/1/attrs',
                'field-unspellable /children/0/children/0/children/2/value',
            ],
        ];

        $enDash = ['type' => 'smart_punctuation', 'kind' => 'en_dash', 'glyph' => '–', 'source' => '--'];
        $emDash = ['type' => 'smart_punctuation', 'kind' => 'em_dash', 'glyph' => '—', 'source' => '---'];

        yield 'two signs that read back as each other' => [
            [$strong($enDash, $emDash, $comment)],
            "{*----- %% x*}\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1',
                'field-unspellable /children/0/children/0/children/2/value',
            ],
        ];

        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_double_quote', 'glyph' => '“', 'source' => '"'];

        yield 'sign with a report of its kind' => [
            [self::text('a'), $quote, self::text('a')],
            "a\"a\n",
            ['field-unspellable /children/0/children/1/kind', 'field-unspellable /children/0/children/1/glyph'],
        ];

        // The first sign reads back without its attributes, and stands for no lost one.
        yield 'lost sign beside a reported one that reads back' => [
            [$unequal + ['attrs' => ['classes' => ['k']]], self::text('a'), $strong(self::text('=='), $unequal, $comment)],
            "!=a{*==!= %% x*}\n",
            [
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/0/children/0/attrs',
                'structure-unspellable /children/0/children/2',
                'structure-unspellable /children/0/children/2/children/1',
                'field-unspellable /children/0/children/2/children/2/value',
            ],
        ];
    }

    /**
     * A block that vanishes and one that reads back as two leave as many blocks, so the places of the blocks do not tell
     * which one is which.
     */
    public function testASignInABlockThatReadsBackHasNoReport(): void
    {
        $unequal = ['type' => 'smart_punctuation', 'kind' => 'not_equal', 'glyph' => '≠', 'source' => '!='];
        $written = $this->writeParagraphs([], [$unequal], [self::text('!'), self::SOFT_BREAK, self::SOFT_BREAK, self::text('x')]);

        $this->assertNotContains('/children/1/children/0', $this->paths($written));

        // The long source takes the group past the bounds of the alignment.
        $written = $this->writeParagraphs(
            [],
            [
                $unequal,
                ['type' => 'strong', 'children' => [self::text('a'), ['type' => 'comment', 'form' => 'line', 'value' => 'x']]],
                ['type' => 'link', 'href' => str_repeat('a', 700), 'children' => [self::text('y')]],
            ],
            [self::text('!'), self::SOFT_BREAK, self::SOFT_BREAK, self::text('x')],
        );

        $this->assertNotContains('/children/1/children/0', $this->paths($written));
    }

    /**
     * A comment that takes a long source does not use up the bounds of the alignment.
     */
    public function testALostSignBesideALongTakenSourceIsReported(): void
    {
        $unequal = ['type' => 'smart_punctuation', 'kind' => 'not_equal', 'glyph' => '≠', 'source' => '!='];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'x'];
        $written = $this->writeParagraphs([
            ['type' => 'strong', 'children' => [self::text('=='), $unequal, $comment]],
            ['type' => 'link', 'href' => str_repeat('a', 700), 'children' => [self::text('y')]],
        ]);

        $this->assertContains('/children/0/children/0/children/1', $this->paths($written));
    }

    /**
     * Past those bounds a sign is still reported where none of its kind reads back.
     */
    public function testALostSignBesideALongTakenTextIsReported(): void
    {
        $unequal = ['type' => 'smart_punctuation', 'kind' => 'not_equal', 'glyph' => '≠', 'source' => '!='];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'x'];
        $written = $this->writeParagraphs([
            ['type' => 'strong', 'children' => [self::text('=='), $unequal, $comment]],
            self::text(str_repeat('ab ', 400) . 'c'),
        ]);

        $this->assertContains('/children/0/children/0/children/1', $this->paths($written));
    }

    /**
     * @param array<array<string, mixed>> ...$paragraphs
     */
    private function writeParagraphs(array ...$paragraphs): WriteResult
    {
        return Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => array_map(static fn (array $inlines): array => ['type' => 'paragraph', 'children' => $inlines], $paragraphs),
        ])));
    }

    /**
     * @return array<string>
     */
    private function paths(WriteResult $written): array
    {
        return array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics);
    }

    /**
     * With an authored source the step waits until that source has failed.
     */
    public function testALayoutKeepsTheEscapesToo(): void
    {
        $blocks = [self::paragraph('[z](u)'), ['type' => 'paragraph', 'children' => [self::text('<===>'), self::SOFT_BREAK]]];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $layout = Carve::parseWithLayout("a\n\nb\n")->layout;

        $this->assertStringContainsString('&lt;===&gt;', Carve::render(Carve::writeWithDiagnostics($tree, null, $layout)->source));
    }

    /**
     * @return array<string, mixed>
     */
    private static function paragraph(string $value): array
    {
        return ['type' => 'paragraph', 'children' => [self::text($value)]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
