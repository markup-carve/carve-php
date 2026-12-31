<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A link or image with a title and no destination is written with `<>`, so CommonMark does not read the title as the
 * destination (carve#8927).
 */
final class MarkdownEmptyDestination8927Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'link' => ["[x]( \"tip\")\n", "[x](<> \"tip\")\n"],
            'image' => ["![x]( \"tip\")\n", "![x](<> \"tip\")\n"],
            'title attribute' => ["[x](){title=\"tip\"}\n", "[x](<> \"tip\")\n"],
            'empty title' => ["[x](){title=\"\"}\n", "[x](<> \"\")\n"],
            'table cell' => ["|= h |\n| [x]( \"tip\") |\n", "| h |\n| --- |\n| [x](<> \"tip\") |\n"],
            'denied link' => ["[x](javascript:a \"tip\")\n", "[x](<> \"tip\")\n"],
            'denied image' => ["![x](javascript:a \"tip\")\n", "![x](<> \"tip\")\n"],
            'denied autolink' => ["<javascript:a>{title=\"tip\"}\n", "[javascript:a](<> \"tip\")\n"],
            'link without title' => ["[x]()\n", "[x]()\n"],
            'image without title' => ["![x]()\n", "![x]()\n"],
            'denied link without title' => ["[x](javascript:a)\n", "[x]()\n"],
            'destination and title' => ["[x](/u \"tip\") ![y](/i \"t\")\n", "[x](/u \"tip\") ![y](/i \"t\")\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testWritesTheEmptyDestination(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
