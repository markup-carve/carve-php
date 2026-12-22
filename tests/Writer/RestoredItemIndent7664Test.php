<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-024: a line restored from its authored source stands at the content column, also where its block is not in the
 * first group of the document.
 */
final class RestoredItemIndent7664Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function restored(): array
    {
        return [
            'list item' => ["- [^\n      \\---->\n", "- [^\n  \\---->\n"],
            'task item' => ["- [x] [^\n      \\---->\n", "- [x] [^\n  \\---->\n"],
            'ordered item' => ["1. [^\n      \\---->\n", "1. [^\n   \\---->\n"],
            'nested item' => ["- a\n  - [^\n        \\---->\n", "- a\n  - [^\n    \\---->\n"],
        ];
    }

    #[DataProvider('restored')]
    public function testLineStandsAtContentColumn(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        foreach (["\\====>\n\n", "\\====>\n\n[^\n\\---->\n\n"] as $before) {
            self::assertSame($before . $expected, Carve::format($before . $source));
            self::assertSame($before . $expected, Carve::format($before . $expected));
        }
    }
}
