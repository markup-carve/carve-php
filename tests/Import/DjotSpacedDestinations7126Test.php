<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7126: whitespace, quotes, angle brackets and backticks in a Djot destination are percent-encoded, as the 0.1
// importer and carve-js main do; Carve cannot spell whitespace there (C2-I-067).
final class DjotSpacedDestinations7126Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provider(): array
    {
        return [
            'link' => ["[x](a` b `c)\n", "[x](a%60%20b%20%60c)\n"],
            'image' => ["![x](a` b `c)\n", "![x](a%60%20b%20%60c)\n"],
            'space' => ["[x](a b)\n", "[x](a%20b)\n"],
            'quote and angle brackets' => ["[x](a\"<b>)\n", "[x](a%22%3Cb%3E)\n"],
            'no-break space' => ["[x](a\u{A0}b)\n", "[x](a%C2%A0b)\n"],
            'reference' => ["[x][r]\n\n[r]: a`b\n", "[x](a%60b)\n"],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));

        $this->assertSame($expected, $result->source);
    }

    public function testRender(): void
    {
        $source = Carve::importDocument("[x](a` b `c)\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame('<p><a href="a%60%20b%20%60c">x</a></p>', Carve::render($source));
    }
}
