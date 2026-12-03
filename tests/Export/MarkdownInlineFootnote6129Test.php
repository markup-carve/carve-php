<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownInlineFootnote6129Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'inline note' => ['a^[n] b', "a[^1] b\n\n[^1]: n\n"],
            'used definition key' => [
                "a[^1] b^[inline]\n\n[^1]: reference",
                "a[^1] b[^2]\n\n[^2]: inline\n[^1]: reference\n",
            ],
            'later definition key' => [
                "a^[first] b^[second]\n\n[^2]: reserved",
                "a[^1] b[^3]\n\n[^1]: first\n[^3]: second\n[^2]: reserved\n",
            ],
            'unresolved reference key' => ['a^[n] b[^1]', "a[^2] b\\[^1\\]\n\n[^2]: n\n"],
            'two inline notes' => ['a^[one] b^[two]', "a[^1] b[^2]\n\n[^1]: one\n[^2]: two\n"],
            'emphasis' => ['a^[an /emphasized/ note]', "a[^1]\n\n[^1]: an *emphasized* note\n"],
            'nested definition' => [
                "a[^n]\n\n[^n]: outer ^[inner]",
                "a[^n]\n\n[^n]: outer [^1]\n[^1]: inner\n",
            ],
            'earlier definition' => [
                "[^n]: reference\n\na^[inline] b[^n]",
                "a[^1] b[^n]\n\n[^n]: reference\n[^1]: inline\n",
            ],
            'container title' => [
                "::: note \"T *b ^[n *s*]*\"\nBody\n:::",
                "**T b [^1]**\n\nBody\n\n[^1]: n **s**\n",
            ],
            'note colon at paragraph start' => ['^[d]: u', "[^1]\\: u\n\n[^1]: d\n"],
            'note colon at line start' => ["a\n^[d]: u", "a\n[^1]\\: u\n\n[^1]: d\n"],
            'note colon within line' => ['a ^[d]: u', "a [^1]: u\n\n[^1]: d\n"],
            'reference colon at line start' => [
                "b\n[^a]: u\n\n[^a]: x",
                "b\n[^a]\\: u\n\n[^a]: x\n",
            ],
            'note colon inside definition' => [
                "a[^a]\n\n[^a]: ^[q]: u",
                "a[^a]\n\n[^a]: [^1]\\: u\n[^1]: q\n",
            ],
        ];
    }

    #[DataProvider('examples')]
    public function testInlineFootnoteExport(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testInlineFootnoteHasNoDiagnostic(): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse('a^[n] b'));

        self::assertSame([], $result->diagnostics);
    }
}
