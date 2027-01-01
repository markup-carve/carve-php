<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-117, C2-W-124: beside a block that reads back as none, every lost CR is reported and no block that reads
 * back is.
 */
final class VanishedBlockReportsTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const BREAK = ['type' => 'soft_break'];

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testOnlyLossesAreReported(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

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
        // CC-9479
        yield 'heading with a CR behind a paragraph of one break, in a quote' => [
            [self::quote(self::leaf(self::BREAK), self::heading("a\r"))],
            ">\n>\n> == a\r\n",
            [
                'structure-unspellable /children/0/children/0/children/0',
                'field-unspellable /children/0/children/1/children/0/value',
            ],
        ];

        yield 'the same at the top level' => [
            [self::leaf(self::BREAK), self::heading("a\r")],
            "\n\n\n== a\r\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/1/children/0/value'],
        ];

        yield 'joined texts with a CR behind a paragraph of one break' => [
            [self::quote(self::leaf(self::BREAK), self::leaf('""', "a\r"))],
            ">\n>\n> \\\"\\\"a\r\n",
            [
                'structure-unspellable /children/0/children/0/children/0',
                'field-unspellable /children/0/children/1/children/1/value',
            ],
        ];

        yield 'heading with a CR behind a paragraph of a CR and a break' => [
            [self::leaf("\r", self::BREAK), self::heading("a\r")],
            "\r\n\n== a\r\n",
            [
                'field-unspellable /children/0/children/0/value',
                'structure-unspellable /children/0/children/1',
                'field-unspellable /children/1/children/0/value',
            ],
        ];

        yield 'direction of the paragraph that vanishes' => [
            [['dir' => 'rtl'] + self::leaf(self::BREAK), self::heading("a\r")],
            "\n\n\n== a\r\n",
            [
                'field-unspellable /children/0/dir',
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/1/children/0/value',
            ],
        ];

        // The CR stands inside the line, so it reads back.
        yield 'escaped text with a CR behind a paragraph of one break' => [
            [self::quote(self::leaf(self::BREAK), self::heading("[z](u)\r", 'a'))],
            ">\n>\n> == \\[z](u)\ra\n",
            ['structure-unspellable /children/0/children/0/children/0'],
        ];

        yield 'escaped text behind an empty heading' => [
            [self::quote(self::heading(self::BREAK), self::leaf('[z](u)a'))],
            "> \\[z](u)a\n",
            ['structure-unspellable /children/0/children/0'],
        ];

        yield 'escaped text in front of a CR and of a paragraph of one break' => [
            [self::leaf("[z](u)\r", 'b'), self::leaf("a\r"), self::leaf(self::BREAK)],
            "\\[z](u)\rb\n\na\r\n",
            ['field-unspellable /children/1/children/0/value', 'structure-unspellable /children/2/children/0'],
        ];

        yield 'empty paragraph in front of a CR, in a quote' => [
            [self::quote(self::leaf(''), self::leaf("a\r"))],
            ">\n>\n> a\r\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/0/children/1/children/0/value'],
        ];

        yield 'empty paragraph in front of a CR, beside another loss' => [
            [self::quote(self::leaf(''), self::leaf("a\r")), self::heading(self::BREAK)],
            ">\n>\n> a\r\n",
            [
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/0/children/1/children/0/value',
                'structure-unspellable /children/1',
            ],
        ];

        yield 'empty paragraph in a quote in a list' => [
            [
                self::leaf("a\r"),
                [
                    'type' => 'list',
                    'marker' => ['kind' => 'bullet', 'char' => '-'],
                    'spacing' => 'tight',
                    'children' => [['type' => 'list_item', 'children' => [self::quote(self::leaf(''), self::leaf('b'))]]],
                ],
            ],
            "a\r\n\n- >\n  >\n  > b\n",
            [
                'field-unspellable /children/0/children/0/value',
                'structure-unspellable /children/1/children/0/children/0/children/0',
            ],
        ];

        // The last paragraph reads back as two, so the quote holds as many blocks as before.
        yield 'empty paragraph beside a paragraph that splits' => [
            [self::quote(self::leaf(''), self::leaf('unchanged'), self::leaf('a', self::BREAK, "\r", self::BREAK, 'b'))],
            ">\n>\n> unchanged\n>\n> a\n> \r\n> b\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/0/children/2/children/2/value'],
        ];

        yield 'shortcut references behind an empty paragraph' => [
            [
                self::quote(self::leaf(''), self::leaf(self::shortcut('a')), self::leaf(self::shortcut('b'))),
                self::leaf("z\r"),
                self::definition('a'),
                self::definition('b'),
            ],
            ">\n>\n> [a]\n>\n> [b]\n\nz\r\n\n[a]: /u\n\n[b]: /u\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/1/children/0/value'],
        ];

        yield 'shortcut references behind a paragraph of a CR and a break' => [
            [
                self::quote(self::leaf("\r", self::BREAK), self::leaf(self::shortcut('a')), self::leaf(self::shortcut('b'))),
                self::definition('a'),
                self::definition('b'),
            ],
            "> \r\n>\n> [a]\n>\n> [b]\n\n[a]: /u\n\n[b]: /u\n",
            [
                'field-unspellable /children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/1',
            ],
        ];

        yield 'shortcut references behind an empty paragraph and one that splits' => [
            [
                self::quote(
                    self::leaf(''),
                    self::leaf('s', self::BREAK, "\r", self::BREAK, 't'),
                    self::leaf(self::shortcut('a')),
                    self::leaf(self::shortcut('b')),
                ),
                self::definition('a'),
                self::definition('b'),
            ],
            ">\n>\n> s\n> \r\n> t\n>\n> [a]\n>\n> [b]\n\n[a]: /u\n\n[b]: /u\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/0/children/1/children/2/value'],
        ];

        yield 'an empty paragraph between two shortcut references, in front of a paragraph that splits' => [
            [
                self::leaf(self::shortcut('a')),
                self::leaf(self::BREAK),
                self::leaf('s', self::BREAK, "\r", self::BREAK, 't'),
                self::leaf(self::shortcut('b')),
                self::definition('a'),
                self::definition('b'),
            ],
            "[a]\n\n\n\ns\n\r\nt\n\n[b]\n\n[a]: /u\n\n[b]: /u\n",
            ['structure-unspellable /children/1/children/0', 'field-unspellable /children/2/children/2/value'],
        ];

        // The paragraph around the reference stands; only its key is lost.
        yield 'a reference with another key behind an empty paragraph' => [
            [
                self::leaf(''),
                self::leaf("z\r", ['key' => 'x*y', 'refForm' => 'collapsed'] + self::shortcut('t')),
                self::definition('x*y'),
            ],
            "\n\n\nz\r[t][]\n\n[x*y]: /u\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/1/children/1/key'],
        ];

        // The paragraph reads back with its first CR.
        yield 'paragraph of two CRs behind a paragraph of one break' => [
            [self::leaf(self::BREAK), self::leaf("\r", "\r")],
            "\n\n\n\r\r\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/1/children/1/value'],
        ];

        // Only the last CR of the heading ends a line.
        yield 'two texts with a CR behind a paragraph of a CR and a break' => [
            [self::quote(self::leaf("\r", self::BREAK), self::heading("\r", "a\r"))],
            "> \r\n>\n> == \ra\r\n",
            [
                'field-unspellable /children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/1',
                'field-unspellable /children/0/children/1/children/1/value',
            ],
        ];

        yield 'escaped text and a CR in one block behind two losses' => [
            [self::leaf(self::BREAK), self::leaf('b', self::BREAK), self::leaf("[z](u)\r", '"', self::BREAK, "a\r")],
            "\n\n\nb\n\n\\[z](u)\r\\\"\na\r\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/1/children/1',
                'field-unspellable /children/2/children/3/value',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function shortcut(string $key): array
    {
        return [
            'type' => 'link',
            'href' => '/u',
            'key' => $key,
            'namespace' => 'link',
            'refForm' => 'shortcut',
            'children' => [['type' => 'text', 'value' => $key]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function definition(string $key): array
    {
        return ['type' => 'link_reference_definition', 'key' => $key, 'href' => '/u', 'namespace' => 'link'];
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array<string, mixed>
     */
    private static function quote(array ...$blocks): array
    {
        return ['type' => 'block_quote', 'children' => $blocks];
    }

    /**
     * @param array<string, mixed>|string ...$inlines
     *
     * @return array<string, mixed>
     */
    private static function heading(array|string ...$inlines): array
    {
        return ['type' => 'heading', 'level' => 2] + self::leaf(...$inlines);
    }

    /**
     * @param array<string, mixed>|string ...$inlines
     *
     * @return array<string, mixed>
     */
    private static function leaf(array|string ...$inlines): array
    {
        return [
            'type' => 'paragraph',
            'children' => array_map(
                static fn (array|string $inline): array => is_string($inline) ? ['type' => 'text', 'value' => $inline] : $inline,
                $inlines,
            ),
        ];
    }
}
