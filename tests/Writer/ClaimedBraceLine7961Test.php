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
 * carve#7961 (C2-W-088, C2-W-125): below a tag brace line, a brace line the block below claims reports its `{` kind.
 */
final class ClaimedBraceLine7961Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSources(): array
    {
        return [
            'paragraph below' => ["\\{#i}\n\\{.d}\nx\n", "\\{#i}\n\\{.d}\nx\n"],
            'colon fence below' => ["\\{#i}\n\\{.d}\n\\:::\n", "\\{#i}\n\\{.d}\n\\:::\n"],
            'heading below' => ["\\{#i}\n\\{.d}\n\\# h\n", "\\{#i}\n\\{.d}\n# h\n"],
            'two brace lines' => ["\\{#i}\n\\{k=v}\n\\{.e}\nx\n", "\\{#i}\n\\{k=v}\n\\{.e}\nx\n"],
            'tag line between' => ["\\{#i}\n\\{.d}\n\\{#e}\n\\{.f}\nx\n", "\\{#i}\n\\{.d}\n\\{#e}\n\\{.f}\nx\n"],
            'every line start' => ["\\{#i}\n\\{.d}\nx\n\\{y\n", "\\{#i}\n\\{.d}\nx\n\\{y\n"],
            'not inside a line' => ["\\{#i}\n\\{.d}\nx {y\n", "\\{#i}\n\\{.d}\nx {y\n"],
            'quote' => ["> \\{#i}\n> \\{.d}\n> x\n", "> \\{#i}\n> \\{.d}\n> x\n"],
            'list item' => ["- \\{#i}\n  \\{.d}\n  x\n", "- \\{#i}\n  \\{.d}\n  x\n"],
            // No plain brace line among the attribute lines: row one only, no kind.
            'tag lines only' => ["\\{#i}\n\\{#d}\nx\n", "\\{#i}\n\\{#d}\nx\n"],
            'mention line' => ["\\{#i}\n\\{@m #n}\nx\n", "\\{#i}\n{@m #n}\nx\n"],
            // CC-3339: no block below claims the brace line.
            'no block below' => ["\\{#i}\n\\{.d}\n", "\\{#i}\n{.d}\n"],
        ];
    }

    #[DataProvider('provideSources')]
    public function testFormatKeepsClaimedBraceLineEscape(string $source, string $expected): void
    {
        $first = Carve::format($source);
        $this->assertSame($expected, $first);
        $this->assertSame($first, Carve::format($first));
        $this->assertTrue(TreeEquality::equal(
            WriterTree::of(Engine::parse($source)),
            WriterTree::of(Engine::parse($first)),
        ));
    }
}
