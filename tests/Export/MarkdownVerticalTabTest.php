<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A vertical tab at the end of the last block is text, not layout.
 */
final class MarkdownVerticalTabTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'paragraph' => ["a\v\n", "a\v\n"],
            'before a space' => ["a\v \n", "a\v\n"],
            'heading' => ["# h\v\n", "# h\v\n"],
            'list item' => ["- a\v\n", "- a\v\n"],
            'quote' => ["> q\v\n", "> q\v\n"],
            'footnote' => ["a[^n]\n\n[^n]: n\v\n", "a[^n]\n\n[^n]: n\v\n"],
            'alone' => ["\v\n", "\v\n"],
            'before another block' => ["a\v\n\nb\n", "a\v\n\nb\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTheExportKeepsIt(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
