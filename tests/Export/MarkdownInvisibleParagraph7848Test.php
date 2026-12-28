<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A paragraph that holds only comments or dropped raw spans writes no line (carve-php#7848).
 */
final class MarkdownInvisibleParagraph7848Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            ["a\n\n{% only a comment %}\n\nb\n\n- {% c %}\n\n  d\n", "a\n\nb\n\n- d\n"],
            ["> {% c %}\n>\n> d\n", "> d\n"],
            ["a\n\n`x`{=tex}\n`y`{=tex}\n\nb\n", "a\n\nb\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testNoLineIsWritten(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
