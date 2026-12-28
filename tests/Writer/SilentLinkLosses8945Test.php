<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a node stays beside a loss where it has a spelling, and no loss of a node is silent.
 */
final class SilentLinkLosses8945Test extends TestCase
{
    /**
     * @var string
     */
    private const NESTED = '![![![![z](u)](u)](u)](u)';

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheNodesStayOrAreReported(array $blocks, string $source, array $losses): void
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
        $spans = [self::code('a'), self::code('b')];
        $second = ['structure-unspellable /children/0/children/1'];
        $legit = self::link('legit', self::text('OK'));
        $note = ['type' => 'footnote', 'key' => 'q', 'namespace' => 'footnote', 'children' => [self::paragraph(self::text('fn'))]];
        $noteRef = ['type' => 'footnote_ref', 'key' => 'q', 'namespace' => 'footnote'];
        $define = static fn (string $key, string $href): array => [
            'type' => 'link_reference_definition',
            'key' => $key,
            'namespace' => 'link',
            'href' => $href,
        ];
        $reference = static fn (string $key, string $href, string $text): array => [
            ...self::link($href, self::text($text)),
            ...['key' => $key, 'namespace' => 'link', 'refForm' => 'full'],
        ];

        yield 'link behind a text that ends in a label' => [
            [self::paragraph(...$spans, ...[self::text('[z][a]'), $legit])],
            "`ab`\\[z]\\[a][OK](legit)\n",
            $second,
        ];

        yield 'link behind a deeper text' => [
            [self::paragraph(...$spans, ...[self::text('![![![![z][a]'), $legit])],
            "`ab`!\\[!\\[!\\[!\\[z]\\[a][OK](legit)\n",
            $second,
        ];

        yield 'image in a link behind such a text' => [
            [self::paragraph(...$spans, ...[self::text('[z][a]'), self::link('legit', self::image('pic', 'i'))])],
            "`ab`\\[z]\\[a][![i](pic)](legit)\n",
            $second,
        ];

        yield 'reference behind such a text' => [
            [self::paragraph(...$spans, ...[self::text('[z][a]'), $reference('r', 'u', 'OK')]), $define('r', 'u')],
            "`ab`\\[z]\\[a][OK][r]\n\n[r]: u\n",
            $second,
        ];

        yield 'image with the target of a text' => [
            [self::paragraph(...$spans, ...[self::text('[[z](u)'), self::image('u', '')])],
            "`ab`\\[\\[z](u)![](u)\n",
            $second,
        ];

        yield 'definition with the target of a text' => [
            [self::paragraph($reference('r', 'u', 'OK'), ...$spans, ...[self::text(self::NESTED)]), $define('r', 'u')],
            "[OK][r]`ab`!\\[!\\[!\\[!\\[z](u)](u)](u)](u)\n\n[r]: u\n",
            ['structure-unspellable /children/0/children/2'],
        ];

        yield 'link text with a footnote label and a bracket' => [
            [self::paragraph(...$spans, ...[self::link('legit', self::text('[^q] ]'))]), $note],
            "`ab`[\\[^q\\] \\]](legit)\n\n[^q]: fn\n",
            $second,
        ];

        yield 'the same behind a nested text' => [
            [self::paragraph(self::text(self::NESTED), ...$spans, ...[self::link('legit', self::text('[^q] ]'))]), $note],
            "!\\[!\\[!\\[!\\[z](u)](u)](u)](u)`ab`[\\[^q\\] \\]](legit)\n\n[^q]: fn\n",
            ['structure-unspellable /children/0/children/2'],
        ];

        yield 'CC-9482' => [
            [self::paragraph($legit, self::text(' '), ...$spans, ...[self::text(self::NESTED)])],
            "[OK](legit) `ab`!\\[!\\[!\\[!\\[z](u)](u)](u)](u)\n",
            ['structure-unspellable /children/0/children/3'],
        ];

        $nested = self::text('![![![z](u)](u)](u)');

        yield 'CC-9483' => [
            [self::paragraph(...$spans, ...[$nested, self::image('pic', 'i'), $nested])],
            "`ab`!\\[!\\[!\\[z](u)](u)](u)![i](pic)!\\[!\\[!\\[z](u)](u)](u)\n",
            $second,
        ];

        yield 'CC-9484' => [
            [self::paragraph($noteRef, ['type' => 'autolink', 'href' => 'https://e.x'], ...$spans, ...[self::text(self::NESTED)]), $note],
            "[^q]<https://e.x>`ab`!\\[!\\[!\\[!\\[z](u)](u)](u)](u)\n\n[^q]: fn\n",
            ['structure-unspellable /children/0/children/3'],
        ];

        yield 'link without a spelling beside another loss' => [
            [self::paragraph(self::link('u v', self::text('c')), ...$spans)],
            "[c](u v)`ab`\n",
            ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/2'],
        ];

        yield 'two lost links around one that stays' => [
            [
                self::paragraph(
                    self::link('u v', self::text('c')),
                    self::text('[z][a]'),
                    $legit,
                    ...$spans,
                    ...[self::link('w x', self::text('[d]'))],
                ),
            ],
            "[c](u v)\\[z]\\[a][OK](legit)`ab`[\\[d\\]](w x)\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/4',
                'structure-unspellable /children/0/children/5',
            ],
        ];

        yield 'break at the end of a quoted paragraph' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [
                        self::paragraph(self::text('[z][a]'), $legit, ['type' => 'soft_break']),
                    ],
                ],
            ],
            "> \\[z]\\[a][OK](legit)\n",
            ['structure-unspellable /children/0/children/0/children/2'],
        ];

        yield 'link in a strong text' => [
            [self::paragraph(['type' => 'strong', 'children' => [...$spans, self::text('[z][a]'), $legit]])],
            "*`ab`\\[z]\\[a][OK](legit)*\n",
            ['structure-unspellable /children/0/children/0/children/1'],
        ];

        $codes = [self::code('a'), self::code('b')];
        $bad = ['type' => 'autolink', 'href' => 'no url'];
        $tooltip = ['tooltip' => "a\n\nb"];

        yield 'link around a code span with a blank line' => [
            [self::paragraph(...$codes, ...[$nested, self::link('legit', self::code('a'), self::code("b\n\nc"))])],
            "`ab`!\\[!\\[!\\[z](u)](u)](u)[`ab  c`](legit)\n",
            [...$second, 'structure-unspellable /children/0/children/3/children/1'],
        ];

        yield 'losses in a lost link' => [
            [
                self::paragraph(
                    ...$codes,
                    ...[
                        $nested,
                        $legit,
                        self::link('u v', ['type' => 'strong', 'children' => []], self::link('in', self::text('y')) + $tooltip),
                    ],
                ),
            ],
            "`ab`!\\[!\\[!\\[z](u)](u)](u)[OK](legit)\\[[y](in \"a  b\")](u v)\n",
            [
                ...$second,
                'structure-unspellable /children/0/children/4',
                'structure-unspellable /children/0/children/4/children/0',
                'field-unspellable /children/0/children/4/children/1/tooltip',
            ],
        ];

        yield 'lost autolink in a strong text and in a link that stay' => [
            [
                self::paragraph(...$codes, ...[['type' => 'strong', 'children' => [self::text('x'), $bad]]]),
                self::paragraph(self::link('legit', self::text('x'), $bad)),
            ],
            "`ab`*x\\<no url>*\n\n[x\\<no url>](legit)\n",
            [
                ...$second,
                'structure-unspellable /children/0/children/2/children/1',
                'structure-unspellable /children/1/children/0/children/1',
            ],
        ];

        yield 'image with a changed tooltip that stays' => [
            [self::paragraph(self::image('in', 'x') + $tooltip, ...$codes, ...[$nested, $legit])],
            "![x](in \"a  b\")`ab`!\\[!\\[!\\[z](u)](u)](u)[OK](legit)\n",
            ['field-unspellable /children/0/children/0/tooltip', 'structure-unspellable /children/0/children/2'],
        ];

        yield 'first of two equal links in front of two breaks' => [
            [
                self::paragraph(
                    self::text('[z][a]'),
                    $legit,
                    self::text(' and '),
                    $legit,
                    ['type' => 'soft_break'],
                    ['type' => 'soft_break'],
                ),
            ],
            "\\[z]\\[a][OK](legit) and [OK](legit)\n",
            ['structure-unspellable /children/0/children/4', 'structure-unspellable /children/0/children/5'],
        ];

        yield 'link of an include, which is written as its path' => [
            [
                self::paragraph(...$codes),
                ['type' => 'include', 'path' => 'a.crv', 'file' => 'a.crv', 'children' => [self::paragraph($legit)]],
            ],
            "`ab`\n\n{{ a.crv }}\n",
            $second,
        ];

        yield 'key with two spaces' => [
            [self::paragraph(...$codes, ...[$reference('foo  bar', 'u', 'x')]), $define('foo  bar', 'u')],
            "`ab`[x][foo  bar]\n\n[foo  bar]: u\n",
            [...$second, 'field-unspellable /children/1/key'],
        ];

        yield 'link in a caption' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [self::paragraph(self::text('q'))],
                    'caption' => ['type' => 'caption', 'children' => [self::paragraph(self::text('[z][a]'), $legit, ...$codes)]],
                ],
            ],
            "> q\n^ \\[z]\\[a][OK](legit)`ab`\n",
            ['structure-unspellable /children/0/caption/children/0/children/3'],
        ];

        yield 'lost link whose text reads as an abbreviation' => [
            [
                self::paragraph(...$codes, ...[self::text('[z][a]'), $legit, self::link('u v', self::text('see HTML now'))]),
                ['type' => 'abbreviation_def', 'key' => 'HTML', 'namespace' => 'abbr', 'expansion' => 'H'],
            ],
            "`ab`\\[z][a][OK](legit)[see HTML now](u v)\n\n*[HTML]: H\n",
            [
                ...$second,
                'structure-unspellable /children/0/children/3',
                'structure-unspellable /children/0/children/4',
            ],
        ];

        yield 'link behind an empty paragraph' => [
            [self::paragraph(), self::paragraph($legit), $define('a', 'u')],
            "[OK](legit)\n\n[a]: u\n",
            ['structure-unspellable /children/0'],
        ];

        yield 'link beside a split behind an empty paragraph' => [
            [self::paragraph(), self::paragraph($legit, ['type' => 'raw_inline', 'format' => 'html', 'value' => "a\n\nb"])],
            "[OK](legit)`a\n\nb`{=html}\n",
            ['structure-unspellable /children/0', 'structure-unspellable /children/1/children/1'],
        ];

        yield 'equal link behind one with a loss and in front of an empty paragraph' => [
            [self::paragraph(self::link('legit', self::text('OK'), $bad)), self::paragraph($legit), self::paragraph(), $define('a', 'u')],
            "[OK\\<no url>](legit)\n\n[OK](legit)\n\n[a]: u\n",
            ['structure-unspellable /children/0/children/0/children/1', 'structure-unspellable /children/2'],
        ];

        yield 'strong text in a lost link that reads as an abbreviation' => [
            [
                self::paragraph(
                    ...$codes,
                    ...[
                        self::text('[z][a]'),
                        $legit,
                        self::link('u v', ['type' => 'strong', 'children' => [self::text('see HTML')]]),
                    ],
                ),
                ['type' => 'abbreviation_def', 'key' => 'HTML', 'namespace' => 'abbr', 'expansion' => 'H'],
            ],
            "`ab`\\[z][a][OK](legit)[*see HTML*](u v)\n\n*[HTML]: H\n",
            [
                ...$second,
                'structure-unspellable /children/0/children/3',
                'structure-unspellable /children/0/children/4',
            ],
        ];

        yield 'links between a paragraph that is gone and one that is split' => [
            [
                self::paragraph(self::text('t')),
                self::paragraph(['type' => 'strong', 'children' => []]),
                self::paragraph($legit),
                self::paragraph(self::link('k', self::text('two')), ['type' => 'math', 'display' => false, 'value' => "a\n\nb"]),
            ],
            "t\n\n\n\n[OK](legit)\n\n[two](k)$`a\n\nb`\n",
            [
                'structure-unspellable /children/1/children/0',
                'structure-unspellable /children/2',
                'structure-unspellable /children/3/children/1',
            ],
        ];

        $gone = self::paragraph(['type' => 'strong', 'children' => []]);
        $isGone = [
            'structure-unspellable /children/0/children/0',
            'structure-unspellable /children/1',
            'field-unspellable /children/2/children/0/value',
        ];

        yield 'link in front of a text that is split' => [
            [$gone, self::paragraph($legit), self::paragraph(self::text("a\n\nb"))],
            "\n\n\n[OK](legit)\n\na\n\nb\n",
            $isGone,
        ];

        yield 'link in front of a math span that is split at CRLF' => [
            [$gone, self::paragraph($legit), self::paragraph(['type' => 'math', 'display' => false, 'value' => "a\r\n\r\nb"])],
            "\n\n\n[OK](legit)\n\n$`a\r\n\r\nb`\n",
            $isGone,
        ];

        $label = [...$codes, self::text('[z][a]'), $legit];
        $soft = ['type' => 'soft_break'];
        $hard = ['type' => 'hard_break'];

        yield 'hard break beside the strong text around a lost link' => [
            [
                [

                    'type' => 'line_block',
                    'children' => [
                        ['type' => 'line', 'children' => [$hard, ['type' => 'strong', 'children' => $label]]],
                    ],
                ],
            ],
            "::: |\n*`ab`\\[z]\\[a][OK](legit)*\n:::\n",
            [
                'structure-unspellable /children/0/children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1/children/0',
                'structure-unspellable /children/0/children/0/children/1/children/1',
            ],
        ];

        yield 'strong text that a second soft break ends' => [
            [self::paragraph(['type' => 'strong', 'children' => [self::text("a\r"), $soft, $soft]])],
            "{*a\r\n\n*}\n",
            ['field-unspellable /children/0/children/0/children/0/value', 'structure-unspellable /children/0/children/0/children/2'],
        ];

        yield 'link that a second soft break ends' => [
            [self::paragraph(self::link('u', self::text('a'), $soft, $soft, self::text('a')))],
            "[a\n\na](u)\n",
            ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/0/children/2'],
        ];

        yield 'hard break in front of a lost soft break' => [
            [self::paragraph(...$label, ...[self::text('x'), $hard, $soft])],
            "`ab`\\[z]\\[a][OK](legit)x\\\n",
            [...$second, 'structure-unspellable /children/0/children/6'],
        ];

        yield 'hard break behind a lost soft break at the start' => [
            [self::paragraph($soft, $hard, ...$label)],
            "\\\n`ab`\\[z]\\[a][OK](legit)\n",
            ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/3'],
        ];

        yield 'hard break that loses its attributes only' => [
            [self::paragraph(...$label, ...[self::text('x'), $hard + ['attrs' => ['classes' => ['c']]]])],
            "`ab`\\[z]\\[a][OK](legit)x\\\n",
            [...$second, 'field-unspellable /children/0/children/5/attrs'],
        ];

        yield 'hard break that stands behind a text that is split' => [
            [
                self::paragraph(self::text("a\n\nb"), self::link('in', self::code('a'), self::link('x', $legit['children'][0])), $hard),
                self::paragraph(self::text('[z][a]'), $legit, ...$codes),
            ],
            "a\n\nb[`a`[OK](x)](in)\\\n\n\\[z]\\[a][OK](legit)`ab`\n",
            [
                'structure-unspellable ',
                'structure-unspellable /children/0/children/1',
                'structure-unspellable /children/0/children/2',
                'structure-unspellable /children/1/children/3',
            ],
        ];

        yield 'hard break that splits the line of a line block' => [
            [['type' => 'line_block', 'children' => [['type' => 'line', 'children' => [...$label, $hard, $hard]]]]],
            "::: |\n`ab`\\[z]\\[a][OK](legit)\\\n:::\n",
            ['structure-unspellable /children/0/children/0/children/1', 'structure-unspellable /children/0/children/0/children/4'],
        ];

        yield 'hard break that stands in front of a line that one splits' => [
            [
                self::paragraph(
                    self::text("a\n\nb"),
                    self::text('q'),
                    self::link('in', self::code('a'), self::link('x', self::text('OK'))),
                    $hard,
                ),
                self::paragraph(self::link('y', self::text('D'))),
                ['type' => 'line_block', 'children' => [['type' => 'line', 'children' => [$hard, ...$label]]]],
            ],
            "a\n\nbq[`a`[OK](x)](in)\\\n\n[D](y)\n\n::: |\n`ab`\\[z]\\[a][OK](legit)\n:::\n",
            [
                'structure-unspellable ',
                'structure-unspellable /children/0/children/2',
                'structure-unspellable /children/0/children/3',
                'structure-unspellable /children/2/children/0/children/0',
                'structure-unspellable /children/2/children/0/children/1',
                'structure-unspellable /children/2/children/0/children/2',
            ],
        ];

        yield 'keys that differ in their letter case' => [
            [
                self::paragraph(...$codes, ...[self::text('[z][OK]'), $reference('ok', 'one', 'OK')]),
                $define('ok', 'one'),
                $define('OK', 'two'),
            ],
            "`ab`\\[z]\\[OK][OK][ok]\n\n[ok]: one\n\n[OK]: two\n",
            $second,
        ];

        yield 'first of two equal links is lost' => [
            [self::paragraph(...$label, ...[self::text(' and '), $legit, self::text("a\n\nb")])],
            "`ab`\\[z][a][OK](legit) and [OK](legit)a\n\nb\n",
            [...$second, 'structure-unspellable /children/0/children/3', 'field-unspellable /children/0/children/6/value'],
        ];

        yield 'last of three equal links is lost' => [
            [
                self::paragraph(
                    ...$codes,
                    ...[self::text('q '), $legit, self::text(' r '), $legit, self::text(' s[z][a]'), $legit, self::text("a\n\nb")],
                ),
            ],
            "`ab`q [OK](legit) r [OK](legit) s\\[z][a][OK](legit)a\n\nb\n",
            [...$second, 'structure-unspellable /children/0/children/7', 'field-unspellable /children/0/children/8/value'],
        ];

        yield 'link in an inline extension without a source' => [
            [self::paragraph(['type' => 'inline_extension', 'name' => 'wiki', 'children' => $label])],
            ":wiki[`ab`\\[z\\]\\[a\\][OK](legit)]\n",
            ['structure-unspellable /children/0/children/0/children/1'],
        ];
    }

    public function testALayoutFollowsTheNodesThatMove(): void
    {
        $tree = Carve::decodeTree(self::json([
            self::paragraph(
                self::link('u v', self::image('pic', 'i'), self::text('c')),
                self::text('[z][a]'),
                self::link('legit', self::text('OK')),
                self::link('u', self::text('t')) + ['key' => 'foo bar', 'namespace' => 'link', 'refForm' => 'full'],
            ),
            ['type' => 'link_reference_definition', 'key' => 'foo bar', 'namespace' => 'link', 'href' => 'u'],
        ]));
        $layout = new Layout([new LayoutNode('/children/0/children/3', rawRef: '[t][foo  bar]')]);
        $written = Carve::writeWithDiagnostics($tree, null, $layout);

        $this->assertSame("\\[![i](pic)c](u v)\\[z]\\[a][OK](legit)[t][foo  bar]\n\n[foo bar]: u\n", $written->source);
        $this->assertSame(['/children/0/children/0'], array_column($written->diagnostics, 'path'));
    }

    /**
     * @param string $body
     * @param array<array<string, mixed>> $nodes
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('sourced')]
    public function testASourcedExtensionStandsForNoOtherNode(string $body, array $nodes, string $source, array $losses): void
    {
        $sourced = [
            'type' => 'inline_extension',
            'name' => 'acme.w',
            'version' => '1',
            'children' => [self::text('k')],
            'fallback' => [self::text('f')],
            'source' => ['form' => 'inline', 'name' => 'w', 'body' => $body],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'acme.w', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [self::paragraph($sourced, ...$nodes)],
        ])));

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_column($written->diagnostics, 'path'));
    }

    /**
     * @return iterable<string, array{string, array<array<string, mixed>>, string, array<string>}>
     */
    public static function sourced(): iterable
    {
        $lost = [self::text('[z][a]'), self::link('legit', self::text('OK'))];
        $core = static fn (array ...$children): array => ['type' => 'inline_extension', 'name' => 'w', 'children' => $children];

        yield 'link in another extension of the name' => [
            'q',
            [self::code('a'), self::code('b'), $core(...$lost)],
            ":w[q]`ab`:w[\\[z\\]\\[a\\][OK](legit)]\n",
            ['/children/0/children/2'],
        ];

        yield 'lost extension of the name and a link that the source holds too' => [
            '[OK](legit)',
            [self::text(' x '), $core(self::text('m'), self::text("a\n\nb")), ...$lost, ...[self::text("a\n\nb")]],
            ":w[[OK](legit)] x :w[ma\n\nb]\\[z][a][OK](legit)a\n\nb\n",
            [
                '/children/0/children/2',
                '/children/0/children/2/children/1/value',
                '/children/0/children/4',
                '/children/0/children/5/value',
            ],
        ];

        yield 'source that holds its own name' => [
            '[OK](legit) :w[q]',
            [self::text(' x '), self::code('a'), self::code('b'), ...$lost, ...[self::text("a\n\nb")]],
            ":w[[OK](legit) :w[q]] x `ab`\\[z][a][OK](legit)a\n\nb\n",
            ['/children/0/children/3', '/children/0/children/5', '/children/0/children/6/value'],
        ];
    }

    public function testALinkWhoseTextIsPartlyNoUtf8HasNoReport(): void
    {
        $written = Carve::writeWithDiagnostics(new Document([
            new Paragraph([new Link([new Text("a\xffOK")], 'legit'), new Text(' '), new Code('a'), new Code('b')]),
        ]));

        $this->assertSame("[a\xffOK](legit) `ab`\n", $written->source);
        $this->assertSame(['/children/0/children/3'], array_column($written->diagnostics, 'path'));
    }

    public function testATextThatIsNoUtf8KeepsTheFirstWrite(): void
    {
        $written = Carve::writeWithDiagnostics(new Document([
            new Paragraph([new Code('a'), new Code('b'), new Text('[z][a]'), new Link([new Text("\xff")], 'legit')]),
        ]));

        $this->assertSame("`ab`\\[z][a][\xff](legit)\n", $written->source);
        $this->assertSame(['/children/0/children/1', '/children/0/children/3'], array_column($written->diagnostics, 'path'));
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
