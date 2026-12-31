<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: beside extensions with a `source`, each lost node gets its report and none that stands.
 */
final class SourcedExtensionReports7994Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $nodes
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheReportsNameTheLostNodes(array $nodes, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'a.b', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => $nodes,
        ])));

        $this->assertSame($source, $written->source);
        $list = UnusedExtensionList::losses((string)json_encode($nodes), name: 'a.b');
        $this->assertSame([...$list, ...$losses], array_column($written->diagnostics, 'path'));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $split = self::text("a\n\nb");
        $label = self::text('[z][a]');

        yield 'first of two extensions is lost' => [
            [
                self::paragraph(
                    self::wiki(self::text("m\n\nn"), self::link('ka')),
                    self::sourced('[OK](zz)'),
                    self::wiki(self::text('m'), self::link('kb')),
                    self::sourced('[OK](zz)'),
                ),
            ],
            ":wiki[m\n\nn[OK](ka)]:wiki[[OK](zz)]:wiki[m[OK](kb)]:wiki[[OK](zz)]\n",
            ['/children/0/children/0', '/children/0/children/0/children/0/value'],
        ];

        yield 'source in a lost extension' => [
            [self::paragraph(self::wiki(self::sourced('[OK](kaa)'), $split), self::text(' '), $label, self::link('kaa'), $split)],
            ":wiki[:wiki[[OK](kaa)]a\n\nb] \\[z]\\[a][OK](kaa)a\n\nb\n",
            [
                '/children/0/children/0',
                '/children/0/children/0/children/1/value',
                '/children/0/children/4/value',
            ],
        ];

        yield 'source two levels down' => [
            [self::paragraph(self::wiki(self::wiki(self::sourced('[OK](ka)'), $split)), $label, self::link('ka'), $split)],
            ":wiki[:wiki[:wiki[[OK](ka)]a\n\nb]]\\[z]\\[a][OK](ka)a\n\nb\n",
            [
                '/children/0/children/0',
                '/children/0/children/0/children/0',
                '/children/0/children/0/children/0/children/1/value',
                '/children/0/children/3/value',
            ],
        ];

        yield 'source that spells another one' => [
            [
                self::paragraph(
                    self::sourced(':wiki[[OK](ka)]'),
                    $split,
                    self::text(' '),
                    self::sourced('[OK](ka)'),
                    self::wiki(self::text('m'), $split),
                ),
            ],
            ":wiki[:wiki[[OK](ka)]]a\n\nb :wiki[[OK](ka)]:wiki[ma\n\nb]\n",
            ['/children/0/children/1/value', '/children/0/children/4', '/children/0/children/4/children/1/value'],
        ];

        yield 'source over two lines of a quote' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [
                        self::paragraph(
                            self::sourced("m\n[OK](ka)"),
                            self::wiki(self::text("m\n\nn"), self::link('kb')),
                        ),
                    ],
                ],
            ],
            "> :wiki[m\n> [OK](ka)]:wiki[m\n>\n> n[OK](kb)]\n",
            ['/children/0/children/0/children/1', '/children/0/children/0/children/1/children/0/value'],
        ];

        yield 'core extension with the spelling of the source' => [
            [
                self::paragraph(
                    self::wiki(self::link('zz')),
                    self::text(' '),
                    self::sourced('[OK](zz)'),
                    self::wiki(self::link('zz'), $split),
                ),
            ],
            ":wiki[[OK](zz)] :wiki[[OK](zz)]:wiki[[OK](zz)a\n\nb]\n",
            ['/children/0/children/3', '/children/0/children/3/children/1/value'],
        ];

        yield 'lost source with the spelling of a core extension' => [
            [self::paragraph(self::text('m'), self::sourced(':wiki[q]'), $split, self::text(' '), self::wiki(self::sourced('q')))],
            "mqa\n\nb :wiki[:wiki[q]]\n",
            ['/children/0/children/1', '/children/0/children/2/value'],
        ];

        yield 'lost source in front of an equal one that stands' => [
            [self::paragraph(self::text('m'), self::sourced(''), self::text(' '), self::sourced(''))],
            "mq :wiki[]\n",
            ['/children/0/children/1'],
        ];

        yield 'source that stays and a lost extension of its name' => [
            [self::paragraph($split, $label, self::sourced('[OK](ka)'), self::text('m')), self::paragraph(self::wiki($split))],
            "a\n\nb\\[z]\\[a]:wiki[[OK](ka)]m\n\n:wiki[a\n\nb]\n",
            [
                '/children/0/children/0/value',
                '/children/1/children/0',
                '/children/1/children/0/children/0/value',
            ],
        ];

        yield 'extensions that differ in a blank and a sign' => [
            [
                self::paragraph(
                    self::wiki(self::link('ka'), self::text('>')),
                    self::wiki(self::link('ka')),
                    self::sourced('[OK] (ka)'),
                    $split,
                ),
            ],
            ":wiki[[OK](ka)>]:wiki[[OK](ka)]:wiki[[OK] (ka)]a\n\nb\n",
            ['/children/0/children/3/value'],
        ];

        yield 'source in a block that has one' => [
            [
                [
                    'type' => 'block_extension',
                    'name' => 'a.b',
                    'version' => '1',
                    'children' => [self::paragraph(self::sourced('abc'))],
                    'fallback' => [self::paragraph(self::text('f'))],
                    'source' => ['form' => 'div', 'name' => 'foo', 'body' => "a\n"],
                ],
                self::paragraph($split),
            ],
            "::: foo\na\n:::\n\na\n\nb\n",
            ['/children/1/children/0/value'],
        ];

        yield 'source behind a label that takes an escape' => [
            [self::paragraph($split, $label, self::sourced('[OK](ka)'), self::text('m'))],
            "a\n\nb\\[z][a]:wiki[[OK](ka)]m\n",
            ['/children/0/children/0/value'],
        ];

        yield 'such a source beside an equal core extension' => [
            [self::paragraph($split, $label, self::wiki(self::link('ka')), self::sourced('[OK](ka)'), self::text('m'))],
            "a\n\nb\\[z][a]:wiki[[OK](ka)]:wiki[[OK](ka)]m\n",
            ['/children/0/children/0/value'],
        ];

        yield 'such a source over two lines of a quote' => [
            [
                [

                    'type' => 'block_quote',
                    'children' => [
                        self::paragraph($split, $label, self::sourced("x\n[OK](ka)"), self::text('m')),
                    ],
                ],
            ],
            "> a\n>\n> b\\[z][a]:wiki[x\n> [OK](ka)]m\n",
            ['/children/0/children/0/children/0/value'],
        ];

        yield 'text that spells a lost source' => [
            [self::paragraph(self::text('x'), self::sourced('[OK](ka)')), self::paragraph(self::text("a\n\n:wiki[[OK](ka)]"))],
            "xq\n\na\n\n:wiki[\\[OK](ka)]\n",
            ['', '/children/0/children/1', '/children/1'],
        ];

        yield 'text behind a source with the same link' => [
            [self::paragraph($split, self::text(' '), self::sourced('[OK](ka)'), self::text(' [OK](ka)'))],
            "a\n\nb :wiki[[OK](ka)] \\[OK](ka)\n",
            ['/children/0/children/0/value'],
        ];

        yield 'link of the tree in front of such a source and text' => [
            [
                self::paragraph(self::text('see '), self::link('ka'), self::text(' now')),
                self::paragraph($split, self::text(' '), self::sourced('[OK](ka)'), self::text(' [OK](ka)')),
            ],
            "see [OK](ka) now\n\na\n\nb :wiki[[OK](ka)] \\[OK](ka)\n",
            ['/children/1/children/0/value'],
        ];

        yield 'lost source in front of such a source and text' => [
            [
                self::paragraph(self::text('x'), self::sourced('[OK](ka)')),
                self::paragraph($split, self::text(' '), self::sourced('[OK](ka)'), self::text(' [OK](ka)')),
            ],
            "xq\n\na\n\nb :wiki[[OK](ka)] \\[OK](ka)\n",
            ['/children/0/children/1', '/children/1/children/0/value'],
        ];

        yield 'source that stands although it is reported with the document' => [
            [
                self::paragraph(
                    $split,
                    self::text(' '),
                    self::link('ka'),
                    self::text(' '),
                    self::sourced('m[^n]'),
                    self::text(' [OK](ka) [^n]'),
                ),
                [
                    'type' => 'footnote',
                    'namespace' => 'footnote',
                    'key' => 'n',
                    'children' => [self::paragraph(self::link('ka'))],
                ],
            ],
            "a\n\nb [OK](ka) :wiki[m[^n]] \\[OK](ka) \\[^n]\n\n[^n]: [OK](ka)\n",
            ['', '/children/0/children/2', '/children/0/children/4'],
        ];

        yield 'citation behind an equal link' => [
            [
                self::paragraph(
                    $split,
                    self::text(' [OK](ka) '),
                    self::link('ka'),
                    [
                        'type' => 'citation_group',
                        'raw' => '[@k, [OK](ka)]',
                        'children' => [['type' => 'citation', 'key' => 'j', 'namespace' => 'citation']],
                    ],
                ),
            ],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, [OK](ka)]\n",
            ['/children/0/children/0/value', '/children/0/children/3'],
        ];

        yield 'text that spells the source' => [
            [self::paragraph($split, self::text(' :wiki[[OK](ka)] '), self::sourced('[OK](ka)'), self::text('m'))],
            "a\n\nb \\:wiki[[OK\\](ka)] :wiki[[OK](ka)]m\n",
            ['/children/0/children/0/value'],
        ];

        yield 'extension in a lost one of its name' => [
            [
                self::paragraph(
                    self::wiki(self::text('m'), self::sourced('q')),
                    self::text("a\n\nb "),
                    self::wiki($split, self::wiki(self::sourced('q'))),
                ),
            ],
            ":wiki[mq]a\n\nb :wiki[a\n\nb:wiki[:wiki[q]]]\n",
            [
                '/children/0/children/0/children/1',
                '/children/0/children/1/value',
                '/children/0/children/2',
                '/children/0/children/2/children/0/value',
                '/children/0/children/2/children/1',
            ],
        ];

        yield 'extension with another text in front of a lost one' => [
            [self::paragraph(self::wiki(self::text('m'), self::sourced('z')), self::text(' and '), self::wiki($split))],
            ":wiki[mq] and :wiki[a\n\nb]\n",
            [
                '/children/0/children/0/children/1',
                '/children/0/children/2',
                '/children/0/children/2/children/0/value',
            ],
        ];

        yield 'source without a fallback in its own paragraph' => [
            [
                self::paragraph(['fallback' => []] + self::sourced('z')),
                self::paragraph(self::text('x '), self::wiki($split), self::text(' y')),
            ],
            ":wiki[z]\n\nx :wiki[a\n\nb] y\n",
            ['/children/1/children/1', '/children/1/children/1/children/0/value'],
        ];

        yield 'lost source beside one that holds another' => [
            [
                self::paragraph(
                    self::wiki(self::link('ka')),
                    self::text(' '),
                    self::sourced('[OK](ka) :wiki[m]'),
                    $split,
                    self::sourced('[OK](ka)'),
                ),
            ],
            ":wiki[[OK](ka)] :wiki[[OK](ka) :wiki[m]]a\n\nbq\n",
            ['/children/0/children/3/value', '/children/0/children/4'],
        ];
    }

    public function testASourceNameOfDigitsIsReported(): void
    {
        $extension = new InlineExtension(
            [],
            'a.b',
            '1',
            fallback: [new Text('q')],
            source: new InlineExtensionSource(InlineExtensionForm::Inline, '1', 'm'),
        );
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph([$extension, new Text(' '), new Code('a'), new Code('b')])]));

        $this->assertSame("q `ab`\n", $written->source);
        $this->assertContains('/children/0/children/3', array_column($written->diagnostics, 'path'));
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
    private static function sourced(string $body): array
    {
        return [
            'type' => 'inline_extension',
            'name' => 'a.b',
            'version' => '1',
            'children' => [],
            'fallback' => [self::text('q')],
            'source' => ['form' => 'inline', 'name' => 'wiki', 'body' => $body],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(string $href): array
    {
        return ['type' => 'link', 'href' => $href, 'children' => [self::text('OK')]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
