<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Literal entity text in Markdown titles (carve#7248, port of carve-js#6042).
 */
final class MarkdownTitleEntities7248Test extends TestCase
{
    private static function markdown(string $source): string
    {
        return Carve::writeTo('markdown', Carve::parse($source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titles(): array
    {
        return [
            'image' => ["![a](/i \"a&#124;b\")\n", "![a](/i \"a&amp;#124;b\")\n"],
            'link' => ["[a](/u \"a&#124;b\")\n", "[a](/u \"a&amp;#124;b\")\n"],
            'named' => ["[a](/u \"a&amp;b\")\n", "[a](/u \"a&amp;amp;b\")\n"],
            'hex' => ["[a](/u \"&#x41;\")\n", "[a](/u \"&amp;#x41;\")\n"],
            'no reference' => ["[a](/u \"a&b & c&#;\")\n", "[a](/u \"a&b & c&#;\")\n"],
            'definition' => ["[a][r]\n\n[r]: /u \"a&#124;b\"\n", "[a](/u \"a&amp;#124;b\")\n"],
        ];
    }

    #[DataProvider('titles')]
    public function testPreservesLiteralTitle(string $source, string $expected): void
    {
        self::assertSame($expected, self::markdown($source));
    }

    public function testKeepsTheLiteralTitleThroughGfmReimport(): void
    {
        $exported = self::markdown("![a](/i \"a&#124;b\")\n");
        self::assertStringContainsString('a&#124;b', Carve::importDocument($exported, ...Opts::import(['from' => 'gfm']))->source);
    }
}
