<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownTerminalSoftBreak6030Test extends TestCase
{
    /**
     * @return array<array{string, string}>
     */
    public static function cases(): array
    {
        return [
            ["x{*a\n*}\n\ny\n", "x**a**\n\ny\n"],
            ["x{/a\n/}\n\ny\n", "x*a*\n\ny\n"],
            ["x{*a\n*}\n\n= y\n", "x**a**\n\n# y\n"],
            ["x{*a\n*}\n\n- y\n", "x**a**\n\n- y\n"],
            ["x{*a\n*}\n\ny\n\nz\n", "x**a**\n\ny\n\nz\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testKeepsOneBlockGap(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
