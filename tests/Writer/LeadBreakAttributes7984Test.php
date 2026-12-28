<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-002, C2-W-117 (carve-php#7984): a soft break in front of a paragraph is reported and does not cut off the
 * attributes above it.
 */
final class LeadBreakAttributes7984Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const SOFT = ['type' => 'soft_break'];

    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheAttributesReadBackOrAreReported(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
        $isReported = in_array('field-unspellable /children/0/attrs', $losses, true);
        $this->assertSame(!$isReported, str_contains(Carve::render($written->source), ' id="a"'));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $a = self::text('a');
        $plain = ['type' => 'paragraph', 'children' => [self::text('x')]];
        $lost = 'structure-unspellable /children/0/children/';

        yield 'ticket' => [[self::named(self::SOFT, $a)], "{#a}\na\n", [$lost . '0']];
        yield 'CC-9503' => [[self::named(self::SOFT, self::text('<===>'))], "{#a}\n\\<\\=\\=\\=\\>\n", [$lost . '0']];
        yield 'two breaks' => [[self::named(self::SOFT, self::SOFT, $a)], "{#a}\na\n", [$lost . '0', $lost . '1']];
        yield 'breaks at both ends' => [[self::named(self::SOFT, $a, self::SOFT)], "{#a}\na\n", [$lost . '0', $lost . '2']];
        yield 'empty text in front' => [[self::named(self::text(''), self::SOFT, $a)], "{#a}\na\n", [$lost . '1']];
        yield 'break with attributes' => [
            [self::named(['type' => 'soft_break', 'attrs' => ['id' => 'b']], self::text('z'))],
            "{#a}\nz\n",
            [$lost . '0', 'field-unspellable /children/0/children/0/attrs'],
        ];

        yield 'loss behind the break' => [
            [self::named(self::SOFT, self::text(' a'))],
            "{#a}\n a\n",
            [$lost . '0', 'field-unspellable /children/0/children/1/value'],
        ];

        yield 'caret behind a blank' => [
            [self::named(self::SOFT, self::text(' '), self::text('^ c'))],
            "{#a}\n \\^ c\n",
            [$lost . '0', 'field-unspellable /children/0/children/1/value'],
        ];

        yield 'caret behind a blank without a break' => [
            [self::named(self::text(' ^ c'))],
            "{#a}\n \\^ c\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'in a quote' => [
            [['type' => 'block_quote', 'children' => [$plain, self::named(self::SOFT, $a)]]],
            "> x\n>\n> {#a}\n> a\n",
            [$lost . '1/children/0'],
        ];

        yield 'in a list' => [
            [
                [
                    'type' => 'list',
                    'marker' => ['kind' => 'bullet', 'char' => '-'],
                    'spacing' => 'tight',
                    'children' => [['type' => 'list_item', 'children' => [self::named(self::SOFT, $a)]]],
                ],
            ],
            "- {#a}\n  a\n",
            [$lost . '0/children/0/children/0'],
        ];

        yield 'no content' => [
            [self::named(self::SOFT), $plain],
            "{#a}\n\n\nx\n",
            ['field-unspellable /children/0/attrs', $lost . '0'],
        ];

        yield 'content between two paragraphs without any' => [
            [self::named(self::SOFT), $plain, self::named(self::SOFT)],
            "{#a}\n\n\nx\n\n{#a}\n",
            [
                'field-unspellable /children/0/attrs', $lost . '0',
                'field-unspellable /children/2/attrs', 'structure-unspellable /children/2/children/0',
            ],
        ];
    }

    /**
     * The attribute line also spells the language, and the first field of a dropped break is reported with it.
     */
    #[DataProvider('languages')]
    public function testTheLanguageReadsBackOrIsReported(string $block, string $source, string $losses): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"paragraph",' . $block . '}]}');
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $paths = array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics);
        $this->assertSame($losses, implode(' ', $paths));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function languages(): iterable
    {
        $first = '/children/0/children/0';
        $a = '{"type":"text","value":"a"}';

        yield 'language' => ['"lang":"fr","children":[{"type":"soft_break"},' . $a . ']', "{:fr}\na\n", $first];
        yield 'no content' => [
            '"lang":"fr","attrs":{"id":"a"},"children":[{"type":"soft_break"}]',
            "{#a :fr}\n",
            '/children/0/attrs /children/0/lang ' . $first,
        ];

        yield 'break with a language' => [
            '"attrs":{"id":"a"},"children":[{"type":"soft_break","lang":"fr","dir":"rtl"},' . $a . ']',
            "{#a}\na\n",
            $first . ' ' . $first . '/lang',
        ];

        yield 'direction only' => [
            '"dir":"rtl","children":[{"type":"soft_break"},' . $a . ']',
            "\na\n",
            '/children/0/dir ' . $first,
        ];
    }

    public function testTheLanguageIsReportedBesideTheAttributesThatTheWriterReports(): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'attrs' => ['classes' => ['k']], 'lang' => 'de', 'children' => [self::text(''), self::SOFT]],
                ['type' => 'paragraph', 'children' => [self::SOFT, self::text('[^n]: z')]],
            ],
        ])));

        $paths = array_column($written->diagnostics, 'path');
        $this->assertContains('/children/0/attrs', $paths);
        $this->assertContains('/children/0/lang', $paths);
    }

    public function testABreakBehindAnEmptyTextLeavesTheCaptionLine(): void
    {
        $caption = ['type' => 'paragraph', 'children' => [self::text(''), ['type' => 'soft_break', 'lang' => 'fr'], self::text('z')]];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'block_quote',
                    'caption' => ['type' => 'caption', 'children' => [$caption]],
                    'children' => [['type' => 'paragraph', 'children' => [self::text('x')]]],
                ],
            ],
        ])));

        $this->assertSame("> x\n^ z\n", $written->source);
        $break = '/children/0/caption/children/0/children/1';
        $this->assertSame([$break, $break . '/lang'], array_column($written->diagnostics, 'path'));
    }

    public function testWithoutAttributesTheBlankLineStays(): void
    {
        $tree = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => [self::SOFT, self::text('... a')]]],
        ]));

        $this->assertSame("\n\\... a\n", Carve::writeWithDiagnostics($tree)->source);
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function named(array ...$children): array
    {
        return ['type' => 'paragraph', 'attrs' => ['id' => 'a'], 'children' => $children];
    }

    /**
     * @return array<string, string>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
