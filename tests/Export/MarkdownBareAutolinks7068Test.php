<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js test/export-markdown-bare-autolinks-7068.test.ts (markup-carve/carve#7068): text that GFM would
 * autolink is escaped where the autolink would start, so a reimport keeps it as text.
 */
final class MarkdownBareAutolinks7068Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function escaped(): array
    {
        return [
            'scheme and www' => ["https://example.com www.example.com\n", "https\\://example.com www\\.example.com\n"],
            'in prose' => ["See https://x.io and www.y.org\n", "See https\\://x.io and www\\.y.org\n"],
            'across spans' => ["[w]{.a}[ww.x.org]{.b}\n", "www\\.x.org\n"],
            'ftp and upper scheme' => ["ftp://x.y HTTP://A.B\n", "ftp\\://x.y HTTP\\://A.B\n"],
            'address' => ["a@b.co\n", "a<!---->@b.co\n"],
            'heading' => ["# www.x.org\n", "# www\\.x.org\n"],
            'list item' => ["- https://x.io\n", "- https\\://x.io\n"],
            'table' => ["| www.x | a@b.co |\n", "|  |  |\n| --- | --- |\n| www\\.x | a<!---->@b.co |\n"],
            'footnote' => ["text[^1]\n\n[^1]: www.x\n", "text[^1]\n\n[^1]: www\\.x\n"],
            'line block' => ["::: |\nwww.x a@b.co\n:::\n", "www\\.x a<!---->@b.co\n"],
        ];
    }

    #[DataProvider('escaped')]
    public function testEscapesTheAutolinkOpener(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function kept(): array
    {
        return [
            'after a letter or digit' => ["xhttps://a.b awww.x 1www.x\n", "xhttps://a.b awww.x 1www.x\n"],
            'link text' => ["[www.x](u) www.y\n", "[www.x](u) www\\.y\n"],
            'code' => ["`www.x` www.y\n", "`www.x` www\\.y\n"],
            'mark boundary' => ["{/www/}.x\n", "*www*.x\n"],
            'colon before scheme' => [":https://ex.org\n", ":https://ex.org\n"],
            'no period' => ["a@b\n", "a@b\n"],
            'no local part' => ["@b.co\n", "@b.co\n"],
            'upper www' => ["WWW.x.org\n", "WWW.x.org\n"],
        ];
    }

    #[DataProvider('kept')]
    public function testLeavesTextGfmDoesNotLink(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
