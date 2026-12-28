<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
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
        $this->assertSame($losses, array_column($written->diagnostics, 'path'));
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
            ":wiki[:wiki[[OK](kaa)]a\n\nb] \\[z][a][OK](kaa)a\n\nb\n",
            [
                '/children/0/children/0',
                '/children/0/children/0/children/1/value',
                '/children/0/children/3',
                '/children/0/children/4/value',
            ],
        ];

        yield 'source two levels down' => [
            [self::paragraph(self::wiki(self::wiki(self::sourced('[OK](ka)'), $split)), $label, self::link('ka'), $split)],
            ":wiki[:wiki[:wiki[[OK](ka)]a\n\nb]]\\[z][a][OK](ka)a\n\nb\n",
            [
                '/children/0/children/0',
                '/children/0/children/0/children/0',
                '/children/0/children/0/children/0/children/1/value',
                '/children/0/children/2',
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

        yield 'source that reads as another one' => [
            [self::paragraph($split, $label, self::sourced('[OK](ka)'), self::text('m'))],
            "a\n\nb[z][a]:wiki[\\[OK](ka)]m\n",
            ['/children/0/children/0/value', '/children/0/children/2'],
        ];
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
