<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-207: a `#` in caption text before the number mark is escaped, also when the importer builds the
 * readonly tree directly and the writer reads its nodes as objects (carve-php#6949).
 */
final class CaptionHashEscape6949Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function captions(): array
    {
        return [
            'a figure panel' => [
                '<figure class="carve-figure-group"><figure class="carve-figure-panel"><img src="a.png" alt="a">'
                . '<figcaption>A #</figcaption></figure></figure>',
                "::: figure\n![a](a.png)\n^ A \\#\n:::\n",
            ],
            'an image' => [
                '<figure><img src="a.png" alt="a"><figcaption># a</figcaption></figure>',
                "![a](a.png)\n^ \\# a\n",
            ],
            'a table' => [
                '<table><caption>a ## b</caption><tr><td>x</td></tr></table>',
                "| x |\n^ a \\#\\# b\n",
            ],
            'a code block' => [
                '<figure><pre><code>x</code></pre><figcaption>Two # more</figcaption></figure>',
                "```\nx\n```\n^ Two \\# more\n",
            ],
            'after emphasis' => [
                '<figure><img src="a.png" alt="a"><figcaption><em>x</em> #</figcaption></figure>',
                "![a](a.png)\n^ /x/ \\#\n",
            ],
        ];
    }

    #[DataProvider('captions')]
    public function testHashInCaptionIsEscaped(string $html, string $expected): void
    {
        $written = Carve::importDocument($html);

        self::assertSame($expected, $written->source);
    }
}
