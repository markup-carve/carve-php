<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 and C2-W-125: a text tick before a code opener takes its own escape, not a bulk kind escape.
 */
final class CodeFencePrefixTicks8088Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'paragraph with later unmatched tick' => ["\\``x` `\n", "\\``x` `\n"],
            'text around code from HTML import' => ["a \\``x` `q\n", "a \\``x` `q\n"],
            'heading' => ["= a \\``x` `q\n", "= a \\``x` `q\n"],
            'quote' => ["> a \\``x` `q\n", "> a \\``x` `q\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testFormatKeepsOnlyTheNecessaryEscape(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testHtmlImportKeepsOnlyThePrefixEscape(): void
    {
        $result = Carve::importDocument('<p>a `<code>x</code> `q</p>');
        self::assertSame("a \\``x` `q\n", $result->source);
    }
}
