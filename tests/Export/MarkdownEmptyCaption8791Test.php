<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A caption without visible text writes nothing (carve#8791).
 */
final class MarkdownEmptyCaption8791Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            ["> q\n^ {% only a comment %}\n\nx\n\n> > q\n> ^ `y`{=latex}\n>\n> x\n", "> q\n\nx\n\n> > q\n>\n> x\n"],
            ["| a |\n^ {% c %}\n\nx\n", "|  |\n| --- |\n| a |\n\nx\n"],
            ["```\na\n```\n^ %% c\n\nx\n", "```\na\n```\n\nx\n"],
            ["![a](b)\n^ {% c %}\n\nx\n", "![a](b)\n\nx\n"],
            ["> q\n^ c {% c %}\n\nx\n", "> q\n\nc\n\nx\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testNoBlankLinesAreAdded(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
