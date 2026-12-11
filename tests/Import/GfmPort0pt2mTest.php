<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports of the 0.1 GFM import assertions behind carve#7051, #7052, #7054, #7056, #7058 and carve-js#5815.
 */
final class GfmPort0pt2mTest extends TestCase
{
    private static function fromGfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }

    private static function html(string $input): string
    {
        return Carve::render(Opts::doc(self::fromGfm($input)), ...Opts::render(['sections' => false]));
    }

    /**
     * carve-js 0.1.17 test/the-markdown-importer-writes-a-canonical-frontmatter-opener.test.ts and -closer.test.ts.
     *
     * @return array<array{string, string}>
     */
    public static function typedFrontmatter(): array
    {
        return [
            ["---toml\ntitle = \"Hi\"\n---\n\nBody.\n", "---toml\ntitle = \"Hi\"\n---\n\nBody.\n"],
            ["--- toml\ntitle = \"Hi\"\n---\n\nBody.\n", "---toml\ntitle = \"Hi\"\n---\n\nBody.\n"],
            ["--- toml\ntitle = \"Hi\"\n--- \t\nBody\n", "---toml\ntitle = \"Hi\"\n---\n\nBody\n"],
            ["---yaml\ntitle: Hi\n--- \nBody\n", "---\ntitle: Hi\n---\n\nBody\n"],
            ["--- yaml\ntitle: a **bold** value\n---\n\nBody.\n", "---\ntitle: a **bold** value\n---\n\nBody.\n"],
        ];
    }

    #[DataProvider('typedFrontmatter')]
    public function testATypedFrontmatterOpenerImportsAsFrontmatter(string $input, string $expected): void
    {
        $this->assertSame($expected, self::fromGfm($input));
        $this->assertSame($expected, Carve::format($expected));
        $this->assertSame(str_ends_with($expected, "Body\n") ? '<p>Body</p>' : '<p>Body.</p>', Carve::render($expected));
    }

    public function testAnUnclosedTypedOpenerAndAFencePairStayAsTheyAre(): void
    {
        $this->assertSame("-\\--toml\n", self::fromGfm("---toml\n"));
        $this->assertSame("<hr>\n<hr>", self::html("---\n--- \t\n"));
    }

    /**
     * carve-js 0.1.17 test/fixtures/markdown-underscore-strike.json, with `<s>` read as `<del>` (C2-M-044).
     *
     * @return array<array{string, string}>
     */
    public static function underscoreStrike(): array
    {
        return [
            ["~a~_b_~\n", '<p><del>a</del>_b_~</p>'],
            ["> ~a~_b_~\n", '<blockquote><p><del>a</del>_b_~</p></blockquote>'],
            ["- ~a~_b_~\n", '<ul><li><del>a</del>_b_~</li></ul>'],
            ["~~a~~_b_~\n", '<p><del>a</del>_b_~</p>'],
            ["~a~__b__~\n", '<p><del>a</del>__b__~</p>'],
            ["~a~_b_\n", '<p><del>a</del>_b_</p>'],
            ["~a~ _b_~\n", '<p><del>a</del> <em>b</em>~</p>'],
            ["~a~*b*~\n", '<p><del>a</del><em>b</em>~</p>'],
            ["~a~_b_ ~\n", '<p><del>a</del>_b_ ~</p>'],
            ["_a_~b~\n", '<p>_a_<del>b</del></p>'],
            ["~_b_~\n", '<p><del><em>b</em></del></p>'],
            ["~ _b_ ~\n", '<p>~ <em>b</em> ~</p>'],
            ["[~a~_b_~](/u)\n", '<p><a href="/u"><del>a</del>_b_~</a></p>'],
            ["é~a~_b_~\n", '<p>é<del>a</del>_b_~</p>'],
            ["~😀~_b_~\n", '<p><del>😀</del><em>b</em>~</p>'],
            ["see ![~a~_b_~](/i)\n", '<p>see <img src="/i" alt="a_b_~"></p>'],
            ["_x b_~c d_~e\n", '<p>_x b_~c d_~e</p>'],
            ["_x b_~ c d_~ e\n", '<p><em>x b</em>~ c d_~ e</p>'],
            ["_x b_~c d!_~e\n", '<p>_x b_~c d!_~e</p>'],
        ];
    }

    #[DataProvider('underscoreStrike')]
    public function testUnderscoreFlanksReadPastATilde(string $input, string $expected): void
    {
        // The 0.1 test folds the whitespace between tags on both sides.
        $this->assertSame(preg_replace('/>\s+</', '><', $expected), preg_replace('/>\s+</', '><', self::html($input)));
    }

    public function testAsterisksStayLiteralWhenStrikeDelimitersChangeTheirFlanks(): void
    {
        // carve-js 0.1.17 test/markdown-underscore-strike.test.ts; carve#7058.
        $this->assertSame("a\\~\\~\\*~~ b*\n", self::fromGfm("a~~*~~ b*\n"));
        $this->assertSame('<p>a~~*~~ b*</p>', self::html("a~~*~~ b*\n"));
        $this->assertSame("x ~ y foo_bar\n", self::fromGfm("x ~ y foo_bar\n"));
    }

    public function testACellTitleBacktickKeepsTheNextCell(): void
    {
        // carve-rs 0.1.14 tests/fixtures/markdown-native-destinations.json row 105; carve#7051.
        $source = self::fromGfm("| [a](/x \"t`\") | `b` |\n|---|---|\n");
        $this->assertSame("|= [a](/x \"t\\`\") |= `b` |\n", $source);
        $this->assertStringContainsString(
            '<th scope="col"><a href="/x" title="t`">a</a></th><th scope="col"><code>b</code></th>',
            Carve::render($source),
        );
    }

    /**
     * @return array<array{string}>
     */
    public static function tickedTitleRows(): array
    {
        return [
            ["|= [a](/x \"t\\`\") |= `b` |\n"],
            ["|= ![a](/x \"t\\`\") |= `b` |\n"],
            ["|= [a](/x \"t\\`\") |= b |= `c` |\n"],
            ["| a | b |\n+ [a](/x \"t\\`\") | `b` |\n"],
        ];
    }

    #[DataProvider('tickedTitleRows')]
    public function testFormatKeepsTheTitleEscapeThatKeepsTheColumns(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    public function testATitleBacktickThatPairsWithNothingIsWrittenAsItIs(): void
    {
        $this->assertSame("|= [a](/x \"t`\") |= b |\n", Carve::format("|= [a](/x \"t\\`\") |= b |\n"));
        $this->assertSame("[a](/x \"t`\") `b`\n", Carve::format("[a](/x \"t\\`\") `b`\n"));
        $this->assertSame("|= [a](/x \"`t`\") |= `b` |\n", Carve::format("|= [a](/x \"\\`t\\`\") |= `b` |\n"));
    }

    public function testFootnoteShapedImageAltTextIsKept(): void
    {
        // carve-js 0.1.17 test/image-alt-escapes.test.ts, "keeps authored footnote text in an image scalar"; carve#7052.
        $this->assertSame('<img src="/i" alt="x [^a|b]">', self::html("![x [^a|b]][i]\n\n[i]: /i\n[^a|b]: Note.\n"));
        $this->assertSame('<img src="/i" alt="x [^a]">', self::html("![x [^a]](/i)\n\n[^a]: Note.\n"));
    }

    public function testRawHtmlInImageAltIsMarkup(): void
    {
        // carve-js#5815: GFM 6.4 keeps the plain string of the description, so a denied image falls back to `a`.
        $this->assertSame("x a y\n", self::fromGfm("x ![<b>a</b>](data:x) y\n"));
        $this->assertSame("x ![a](/i) y\n", self::fromGfm("x ![<b>a</b>](/i) y\n"));
    }

    /**
     * carve-rs 0.1.14 tests/fixtures/markdown-native-destinations.json, read by
     * src/markdown_import/markdown_native_destination_tests.rs; carve#7054.
     *
     * @return array<array{string, string}>
     */
    public static function recoveredDestinations(): array
    {
        return [
            ['[a](/x( "t")', '<p><a href="/x(" title="t">a</a></p>'],
            ["[a](/x( 't')", '<p><a href="/x(" title="t">a</a></p>'],
            ['[a](/x( (t))', '<p><a href="/x(" title="t">a</a></p>'],
            ['[a](/x(( "t")', '<p><a href="/x((" title="t">a</a></p>'],
            ['![a](/x( "t")', '<img src="/x(" alt="a" title="t">'],
            ['[a](/x[a](/u "t")', '<p><a href="/x[a](/u" title="t">a</a></p>'],
            ['[a](/x`code`( "t")', '<p><a href="/x`code`(" title="t">a</a></p>'],
            ['[a](/x\\ )', '<p><a href="/x\\">a</a></p>'],
            ['[a](<\\>>)', '<p><a href="&gt;">a</a></p>'],
            ['[a](/x()', '<p>[a](/x()</p>'],
        ];
    }

    #[DataProvider('recoveredDestinations')]
    public function testAnUnmatchedDestinationOpenerIsRecovered(string $input, string $expected): void
    {
        $this->assertSame($expected, preg_replace('/>\s+</', '><', self::html($input)));
    }

    public function testALineBreakInsideAnAngleDestinationStaysText(): void
    {
        // Ruling A of carve#7194 replaces the two 0.1 angle rows in recoveredDestinations.
        $rows = [
            ["[a](<a\\\nb>)", "[a](<a\\\nb>)\n", "<p>[a](&lt;a<br>\nb&gt;)</p>"],
            ["> [a](<a\\\n   b>)", "> [a](<a\\\n> b>)\n", "<blockquote><p>[a](&lt;a<br>\nb&gt;)</p></blockquote>"],
        ];
        foreach ($rows as [$input, $source, $html]) {
            $imported = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
            $this->assertSame($source, $imported->source);
            $this->assertSame($html, Carve::render($source, ...Opts::render(['sections' => false])));
            $this->assertSame([], array_values(array_filter(
                $imported->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'markdown-link',
            )));
        }
    }

    /**
     * Recovery scanned the rest of the line at every `](`, so a line of them imported in quadratic time.
     *
     * @return array<string, array{string}>
     */
    public static function recoveryRuns(): array
    {
        return [
            'bare closers' => ['a]('],
            'links' => ['[a]('],
            'unmatched openers' => ['[a](b('],
            'angle openers' => ["[a](<b\\\n"],
            'recovered links' => ['[a](b( "t") '],
        ];
    }

    #[DataProvider('recoveryRuns')]
    public function testRecoveryIsLinear(string $unit): void
    {
        $small = str_repeat($unit, 250) . "\n";
        $large = str_repeat($unit, 2000) . "\n";
        $excess = Linearity::excess(static fn () => self::fromGfm($small), static fn () => self::fromGfm($large), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }
}
