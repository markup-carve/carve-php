<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\SettledText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a link stays beside a line end, a blank line or a blank that has no spelling (CC-9518).
 */
final class SettledLines8945Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheLinkStays(array $blocks, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(self::json($blocks)));

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $codes = [self::code('a'), self::code('b')];
        $legit = self::link('legit', self::text('OK'));
        $label = [...$codes, self::text('[z][a]'), $legit];
        $hard = ['type' => 'hard_break'];
        $soft = ['type' => 'soft_break'];
        $second = ['structure-unspellable /children/0/children/1'];

        yield 'text with a line feed' => [
            [self::paragraph(...$label, ...[self::text("x\ny")])],
            "`ab`\\[z]\\[a][OK](legit)x\ny\n",
            [...$second, 'field-unspellable /children/0/children/4/value'],
        ];

        yield 'empty text behind breaks at the end' => [
            [self::paragraph(...$label), self::paragraph(self::text('q'), $soft, $soft, self::text(''))],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\n",
            [...$second, 'structure-unspellable /children/1/children/2', 'structure-unspellable /children/1/children/3'],
        ];

        yield 'empty text behind a blank line at the end' => [
            [self::paragraph(...$label), self::paragraph(self::text("q\n\n"), self::text(''))],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\n",
            [...$second, 'field-unspellable /children/1/children/0/value'],
        ];

        yield 'blank behind breaks at the end' => [
            [self::paragraph(...$label), self::paragraph(self::text('q'), $soft, $soft, self::text(' '))],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\n",
            [...$second, 'structure-unspellable /children/1/children/1', 'structure-unspellable /children/1/children/2'],
        ];

        yield 'break with a field in front of a text with a line feed' => [
            [self::paragraph(...$label), self::paragraph(self::text('q'), ['lang' => 'en'] + $hard, self::text("\nw"))],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\\\n\nw\n",
            [
                'structure-unspellable ',
                ...$second,
                'field-unspellable /children/1/children/1/lang',
                'structure-unspellable /children/1/children/2',
            ],
        ];

        yield 'break with a field behind a blank line' => [
            [
                self::paragraph(...$label),
                self::paragraph(self::text('q'), $hard, $soft, ['lang' => 'en'] + $hard, $hard, self::text('e')),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\\\n\n\\\n\\\ne\n",
            [
                ...$second,
                'structure-unspellable /children/1/children/2',
                'field-unspellable /children/1/children/3/lang',
            ],
        ];

        yield 'lost link in an extension that a blank line ends' => [
            [self::paragraph(self::wiki(self::text("a\n\nb"), self::text('[z][a]'), $legit))],
            ":wiki[a\n\nb\\[z][a][OK](legit)]\n",
            [
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/2',
            ],
        ];

        yield 'such an extension in another one' => [
            [self::paragraph(self::wiki($legit, self::wiki(self::text("a\n\nb"), self::text('[z][a]'), $legit)))],
            ":wiki[[OK](legit):wiki[a\n\nb\\[z][a][OK](legit)]]\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1',
                'field-unspellable /children/0/children/0/children/1/children/0/value',
                'structure-unspellable /children/0/children/0/children/1/children/2',
            ],
        ];

        yield 'CR in front of a line feed in a cell' => [
            [self::paragraph(...$label), self::cell(self::code('q'), self::text("a\r\nb"))],
            "`ab`\\[z]\\[a][OK](legit)\n\n| `q`a\r b |\n",
            [...$second, 'field-unspellable /children/1/children/0/children/0/children/0/children/0/children/1/value'],
        ];

        yield 'split text that loses its language too' => [
            [
                self::paragraph(...$label),
                self::paragraph(['type' => 'strong', 'children' => [['lang' => 'en'] + self::text("a\n\nb")]]),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\n\\*a\n\nb*\n",
            [
                ...$second,
                'structure-unspellable /children/1/children/0',
                'field-unspellable /children/1/children/0/children/0/lang',
                'field-unspellable /children/1/children/0/children/0/value',
            ],
        ];

        foreach (['hard' => [$hard, '\\'], 'soft' => [$soft, '']] as $kind => [$break, $mark]) {
            yield "$kind break with fields in front of a blank line" => [
                [
                    self::paragraph(...$label),
                    self::paragraph(
                        self::text('q'),
                        ['attrs' => ['classes' => ['x']], 'lang' => 'en'] + $break,
                        $soft,
                        self::text('w'),
                    ),
                ],
                "`ab`\\[z]\\[a][OK](legit)\n\nq$mark\n\nw\n",
                [
                    ...$second,
                    'field-unspellable /children/1/children/1/attrs',
                    'field-unspellable /children/1/children/1/lang',
                    'structure-unspellable /children/1/children/2',
                ],
            ];
        }

        yield 'text with blank lines in front of the link' => [
            [self::paragraph(self::text("\n\nx \n\t\n\r\n y[z][a]"), $legit)],
            "x\n\ny\\[z]\\[a][OK](legit)\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'node behind a blank line in a quote' => [
            [
                [

                    'type' => 'block_quote',
                    'children' => [
                        self::paragraph(self::text("p\n\nq"), self::link('u v', self::text('c')), self::text('[z][a]'), $legit),
                        self::paragraph(self::link('u v', self::text('d'))),
                    ],
                ],
            ],
            "> p\n>\n> q[c](u v)[z][a][OK](legit)\n>\n> [d](u v)\n",
            [
                'field-unspellable /children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/1',
                'structure-unspellable /children/0/children/1/children/0',
            ],
        ];

        yield 'strong text that a blank line ends' => [
            [self::paragraph(...$label, ...[['type' => 'strong', 'children' => [self::text("x\n\ny")]]])],
            "`ab`\\[z]\\[a][OK](legit)*x\n\ny*\n",
            [
                ...$second,
                'structure-unspellable /children/0/children/4',
                'field-unspellable /children/0/children/4/children/0/value',
            ],
        ];

        yield 'heading with a blank line' => [
            [['type' => 'heading', 'level' => 2, 'children' => [...$label, self::text("x\n\ny")]]],
            "== `ab`\\[z]\\[a][OK](legit)x\n\ny\n",
            [...$second, 'field-unspellable /children/0/children/4/value'],
        ];

        yield 'soft breaks that make a blank line' => [
            [self::paragraph(...$label, ...[$hard, $soft, $soft, self::text('y')])],
            "`ab`\\[z]\\[a][OK](legit)\\\n\ny\n",
            [...$second, 'structure-unspellable /children/0/children/5', 'structure-unspellable /children/0/children/6'],
        ];

        yield 'paragraphs that blank lines of all kinds end' => [
            [
                self::paragraph(...$label, ...[self::text("x\n\ny")]),
                self::paragraph(...$label, ...[$soft, $soft, self::text('y')]),
                self::paragraph(...$label, ...[self::link('v', self::text("x\n\ny")), self::image('pic', "i\n\nj")]),
            ],
            "`ab`\\[z]\\[a][OK](legit)x\n\ny\n\n`ab`\\[z]\\[a][OK](legit)\n\ny\n\n"
                . "`ab`\\[z]\\[a][OK](legit)\\[x\n\ny](v)![i\n\nj](pic)\n",
            [
                ...$second,
                'field-unspellable /children/0/children/4/value',
                'structure-unspellable /children/1/children/1',
                'structure-unspellable /children/1/children/5',
                'structure-unspellable /children/2/children/1',
                'structure-unspellable /children/2/children/4',
                'field-unspellable /children/2/children/4/children/0/value',
                'structure-unspellable /children/2/children/5',
            ],
        ];

        yield 'blank in front of the first text' => [
            [self::paragraph(self::text(' x'), ...$label)],
            "x`ab`\\[z]\\[a][OK](legit)\n",
            ['field-unspellable /children/0/children/0/value', 'structure-unspellable /children/0/children/2'],
        ];

        yield 'blank and line feed in the first text' => [
            [self::paragraph(self::text(" a\nb"), ...$label)],
            "a\nb`ab`\\[z]\\[a][OK](legit)\n",
            ['field-unspellable /children/0/children/0/value', 'structure-unspellable /children/0/children/2'],
        ];

        yield 'blank behind a line feed of another text' => [
            [
                self::paragraph(...$label),
                self::paragraph(self::text("q\n"), self::text(' x'), self::code('b'), self::text('[z][a]'), $legit),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\nq\nx`b`\\[z]\\[a][OK](legit)\n",
            [
                ...$second,
                'field-unspellable /children/1/children/0/value',
                'field-unspellable /children/1/children/1/value',
            ],
        ];

        yield 'list of one item whose spacing is lost' => [
            [
                [

                    'type' => 'list',
                    'marker' => [
                        'kind' => 'bullet',
                        'char' => '-',
                    ],
                    'spacing' => 'loose',
                    'children' => [
                        ['type' => 'list_item', 'children' => [self::paragraph(...$label)]],
                    ],
                ],
            ],
            "- `ab`\\[z]\\[a][OK](legit)\n",
            ['field-unspellable /children/0/spacing', 'structure-unspellable /children/0/children/0/children/0/children/1'],
        ];

        yield 'carriage return that is content' => [
            [
                self::paragraph(...$label),
                self::paragraph(self::text("X\n\rY")),
                self::paragraph(['type' => 'strong', 'children' => [self::text("a\n\rb")]]),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\nX\n\rY\n\n*a\n\rb*\n",
            [
                ...$second,
                'field-unspellable /children/1/children/0/value',
                'field-unspellable /children/2/children/0/children/0/value',
            ],
        ];

        yield 'loss behind a paragraph that ends in blank lines' => [
            [
                self::paragraph(...$label),
                self::paragraph(self::text("foo\n\n"), self::text("\n")),
                self::paragraph(...$codes, ...[self::text('b') + ['lang' => 'en']]),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\nfoo\n\n`ab`b\n",
            [
                ...$second,
                'field-unspellable /children/1/children/0/value',
                'field-unspellable /children/1/children/1/value',
                'structure-unspellable /children/2/children/1',
                'field-unspellable /children/2/children/2/lang',
            ],
        ];

        /** @var array{children: array<array<string, mixed>>} $table */
        $table = json_decode(Carve::encodeTree(Carve::parse("```=csv\nx,\"a\nb\"\n```\n")), true);

        yield 'line feed in the cell of a delimited table' => [
            [self::paragraph(...$label), ...$table['children']],
            "`ab`\\[z]\\[a][OK](legit)\n\n```=csv\nx,\"a\nb\"\n```\n",
            $second,
        ];

        yield 'line feed in what an include holds' => [
            [
                self::paragraph(...$label),
                ['type' => 'include', 'path' => 'a.crv', 'file' => 'a.crv', 'children' => [self::paragraph(self::text("a\nb"))]],
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\n{{ a.crv }}\n",
            $second,
        ];

        yield 'loose list that holds its spacing without an empty paragraph' => [
            [
                self::paragraph(...$label),
                self::looseList([self::paragraph(self::text('x')), self::paragraph($soft)], [self::paragraph(self::text('y'))]),
            ],
            "`ab`\\[z]\\[a][OK](legit)\n\n- x\n\n- y\n",
            [
                ...$second,
                'structure-unspellable /children/1/children/0/children/1',
                'structure-unspellable /children/1/children/0/children/1/children/0',
            ],
        ];
    }

    /**
     * The brackets of a copied citation can take a text or a link in, so no line beside one is split.
     *
     * @param string $raw
     * @param array<array<string, mixed>> $before
     * @param array<array<string, mixed>> $behind
     * @param string $source
     */
    #[DataProvider('citations')]
    public function testATreeWithACopiedCitationKeepsItsLinks(string $raw, array $before, array $behind, string $source): void
    {
        $cited = [

            'type' => 'citation_group',
            'raw' => $raw,
            'children' => [
                ['type' => 'citation', 'key' => 'j', 'namespace' => 'citation'],
            ],
        ];
        $tree = self::json([
            self::paragraph(['type' => 'strong', 'children' => [...$before, $cited, ...$behind]]),
            ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'],
        ]);

        $this->assertSame($source . "\n\n[q]: u\n", Carve::writeWithDiagnostics(Carve::decodeTree($tree))->source);
    }

    /**
     * @return iterable<string, array{string, array<array<string, mixed>>, array<array<string, mixed>>, string}>
     */
    public static function citations(): iterable
    {
        $link = [self::link('kb', self::text('OK'))];

        yield 'link behind the citation' => [
            '[@k, \] [OK](kc)]',
            [self::text("e\n\nf")],
            $link,
            "\\*e\n\nf[@k, ] [OK](kc)][OK](kb)*",
        ];

        yield 'reference in the split text' => [
            '[@k, [OK](kc)]',
            [self::text("e\n\nf[z][q]")],
            $link,
            "\\*e\n\nf\\[z]\\[q][@k, [OK](kc)][OK](kb)*",
        ];
    }

    public function testALongRunOfLineEndsKeepsTheTextAroundIt(): void
    {
        $limit = (string)ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000');
        try {
            $lines = (array)(new SettledText())->lines(new Text('a' . str_repeat("\n", 1500) . 'b'), false, false);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $value = static fn (?Node $node): ?string => $node instanceof Text ? $node->value : null;
        $this->assertSame(['a', null, 'b'], array_map($value, $lines));
    }

    public function testALongRunOfBlanksIsReadOnce(): void
    {
        $text = new Text('a' . str_repeat(' ', 200000) . "b\nc");
        $start = hrtime(true);
        $lines = (new SettledText())->lines($text, false, false);

        $this->assertCount(3, (array)$lines);
        $this->assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @param array<array<string, mixed>> ...$items The blocks of each item.
     *
     * @return array<string, mixed>
     */
    private static function looseList(array ...$items): array
    {
        return [
            'type' => 'list',
            'marker' => ['kind' => 'bullet', 'char' => '-'],
            'spacing' => 'loose',
            'children' => array_map(static fn (array $blocks): array => ['type' => 'list_item', 'children' => $blocks], $items),
        ];
    }

    /**
     * @param array<string, mixed> ...$inlines
     *
     * @return array<string, mixed> A table of one cell.
     */
    private static function cell(array ...$inlines): array
    {
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $inlines]]];

        return [
            'type' => 'table',
            'columns' => [['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]]],
        ];
    }

    /**
     * @param array<array<string, mixed>> $blocks
     */
    private static function json(array $blocks): string
    {
        return (string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]);
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }

    /**
     * @param string $href
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function link(string $href, array ...$children): array
    {
        return ['type' => 'link', 'href' => $href, 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function wiki(array ...$children): array
    {
        return ['type' => 'inline_extension', 'name' => 'wiki', 'children' => $children];
    }

    /**
     * @return array<string, mixed>
     */
    private static function image(string $src, string $alt): array
    {
        return ['type' => 'image', 'src' => $src, 'alt' => $alt];
    }

    /**
     * @return array<string, mixed>
     */
    private static function code(string $value): array
    {
        return ['type' => 'code', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
