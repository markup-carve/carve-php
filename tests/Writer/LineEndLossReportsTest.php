<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-117: every CR and soft break lost at a line end is reported, also beside another loss and beside texts
 * that need escapes.
 */
final class LineEndLossReportsTest extends TestCase
{
    /**
     * @var array
     */
    private const SOFT_BREAK = ['type' => 'soft_break'];

    /**
     * @param list<array<string, mixed>> $blocks
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testEachLossIsReported(array $blocks, string $source, array $losses): void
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
     * @return iterable<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function trees(): iterable
    {
        yield 'joined texts behind a paragraph of one CR' => [
            [self::paragraph("\r"), self::paragraph("[z](u)\r", "*b*\r")],
            "\r\n\n\\[z](u)\r\\*b*\r\n",
            ['field-unspellable /children/0/children/0/value', 'field-unspellable /children/1/children/1/value'],
        ];

        yield 'paragraph of one CR behind an escaped text' => [
            [self::paragraph("^[n]\r"), self::paragraph("\r")],
            "^\\[n]\r\n\n\r\n",
            ['field-unspellable /children/0/children/0/value', 'field-unspellable /children/1/children/0/value'],
        ];

        yield 'three paragraphs' => [
            [self::paragraph("\r"), self::paragraph("[z](u)\r"), self::paragraph("{a}\r")],
            "\r\n\n\\[z](u)\r\n\n{a}\r\n",
            [
                'field-unspellable /children/0/children/0/value',
                'field-unspellable /children/1/children/0/value',
                'field-unspellable /children/2/children/0/value',
            ],
        ];

        yield 'soft break behind the CR' => [
            [self::paragraph("a\r", self::SOFT_BREAK), self::paragraph('[z](u)')],
            "a\r\n\n\\[z](u)\n",
            ['field-unspellable /children/0/children/0/value', 'structure-unspellable /children/0/children/1'],
        ];

        yield 'soft break in one block and a CR in the next' => [
            [self::paragraph("*b*\r", self::SOFT_BREAK), self::paragraph('- i', "[z](u)\r", "{a}\r")],
            "\\*b*\r\n\n\\- i\\[z](u)\r{a}\r\n",
            [
                'field-unspellable /children/0/children/0/value',
                'structure-unspellable /children/0/children/1',
                'field-unspellable /children/1/children/2/value',
            ],
        ];

        yield 'moved blocks in front of another CR' => [
            [
                self::paragraph('*b*', self::SOFT_BREAK, "\r", self::SOFT_BREAK, 'z'),
                self::paragraph("y\r"),
            ],
            "\\*b*\n\r\nz\n\ny\r\n",
            ['field-unspellable /children/0/children/2/value', 'field-unspellable /children/1/children/0/value'],
        ];

        // The marker keeps no line, so the text behind it takes the escape of a line of its own.
        yield 'heading that starts with a CR' => [
            [['type' => 'heading', 'level' => 2] + self::paragraph("\r", self::SOFT_BREAK, '%% c')],
            "== \r\n   \\%% c\n",
            ['structure-unspellable /children/0'],
        ];

        // C2-W-146: a Markdown pair beside a CR keeps its backslashes.
        yield 'pair of doubled marks behind a paragraph of one CR' => [
            [['type' => 'div', 'children' => [self::paragraph("\r"), self::paragraph('**b**')]]],
            ":::\n\r\n\n\\*\\*b**\n:::\n",
            ['field-unspellable /children/0/children/0/children/0/value'],
        ];

        yield 'pair of doubled marks in a line block' => [
            [
                [
                    'type' => 'line_block',
                    'children' => [['type' => 'line'] + self::paragraph("a\r"), ['type' => 'line'] + self::paragraph('~~s~~')],
                ],
            ],
            "::: |\na\r\n\\~\\~s~~\n:::\n",
            ['field-unspellable /children/0/children/0/children/0/value'],
        ];

        yield 'soft break behind a CR below a paragraph of one CR' => [
            [self::paragraph("\r"), self::paragraph("[z](u)\r", self::SOFT_BREAK)],
            "\r\n\n\\[z](u)\r\n",
            [
                'field-unspellable /children/0/children/0/value',
                'field-unspellable /children/1/children/0/value',
                'structure-unspellable /children/1/children/1',
            ],
        ];

        // C2-W-166: `fmt` drops the CR, so only the recommended escapes conform.
        yield 'escapes before a CR' => [
            [self::paragraph("<===>\r")],
            "\\<\\=\\=\\=\\>\r\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'escapes behind a block with a CR' => [
            [self::paragraph("a\r"), self::paragraph('<===>')],
            "a\r\n\n\\<\\=\\=\\=\\>\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'escapes in a heading' => [
            [['type' => 'heading', 'level' => 2] + self::paragraph("<===>\r")],
            "== \\<\\=\\=\\=\\>\r\n",
            ['field-unspellable /children/0/children/0/value'],
        ];
    }

    /**
     * @param array<string, mixed>|string ...$inlines
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array|string ...$inlines): array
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
