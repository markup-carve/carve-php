<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A first line the export drops leaves no empty line (carve#8789).
 */
final class MarkdownDroppedFirstLine8789Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            ["a\n\n`\\newpage`{=latex}\nb\n\n- `x`{=latex}\n  c\n\n> `x`{=latex}\n> d\n", "a\n\nb\n\n- c\n\n> d\n"],
            ["a\n\n```=html\n```\n\nb\n", "a\n\nb\n"],
            ["`x`{=latex}\n- a\n", "\\- a\n"],
            ["`x`{=latex}\n1. a\n", "1\\. a\n"],
            ["[^n]: `x`{=latex}\n  d\n\nx[^n]\n", "x[^n]\n\n[^n]: d\n"],
            ["a\n`x`{=latex}\nb\n", "a\nb\n"],
            ["`y`{=latex}\n:-:\n", ":-:\n"],
            ["a\n:-:\n", "a\n\\:-:\n"],
            ["a\n`x`{=latex}\n:-:\nb\n", "a\n\\:-:\nb\n"],
            ["a | b\n`x`{=latex}\n`y`{=latex}\n:-: | :-:\n", "a | b\n:-: \\| :-:\n"],
            ["`x`{=latex}\n`y`{=latex}\n:-:\nb\n", ":-:\nb\n"],
            ["a\n\n```=html\n\n\n<b>\n```\n\nb\n", "a\n\n&lt;b&gt;\n\nb\n"],
            ["> ```=html\n>\n> <b>\n> ```\n", "> &lt;b&gt;\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testNoEmptyLineIsLeft(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
