<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7130 (C2-W-088, C2-W-002): an attribute line above an escaped brace line keeps the block's attributes when
 * the paragraph takes its authored content inside a container, with the attributes as the writer spells them.
 */
final class AttributeLineAboveEscapedBrace7130Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSources(): array
    {
        return [
            'quote' => ["> {.d}\n> \\{.f}\n", "> {.d}\n> \\{.f}\n"],
            'list item' => ["- {.d}\n  \\{.f}\n", "- {.d}\n  \\{.f}\n"],
            'one column in' => [" {.d}\n \\{.f}\n", "{.d}\n\\{.f}\n"],
            'column 0' => ["{.d}\n\\{.f}\n", "{.d}\n\\{.f}\n"],
            'nested quote' => ["> > {#i}\n> > \\{#g}\n", "> > {#i}\n> > \\{#g}\n"],
            'quote in item' => ["- > {.d k=v}\n  > \\{.f}\n", "- > {.d k=v}\n  > \\{.f}\n"],
            'two content lines' => ["> {.d}\n> \\{.f}\n> more\n", "> {.d}\n> \\{.f}\n> more\n"],
            'two attribute lines' => ["> {.d}\n> {.e}\n> \\{.f}\n", "> {.d .e}\n> \\{.f}\n"],
            'two attribute lines, column 0' => ["{.d}\n{.e}\n\\{.f}\n", "{.d .e}\n\\{.f}\n"],
            'second paragraph' => ["> x\n>\n> {.d}\n> \\{.f}\n", "> x\n>\n> {.d}\n> \\{.f}\n"],
        ];
    }

    #[DataProvider('provideSources')]
    public function testFormatKeepsTheAttributeLine(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
        $this->assertSame($expected, Carve::format($expected));
        $this->assertTrue(TreeEquality::equal(
            WriterTree::of(Engine::parse($source)),
            WriterTree::of(Engine::parse($expected)),
        ));
    }
}
