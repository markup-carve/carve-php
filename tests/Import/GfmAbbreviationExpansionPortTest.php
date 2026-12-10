<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportLosses;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmAbbreviationExpansionPortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function expansions(): array
    {
        return [
            'strike' => ['~~strike~~', '~strike~'],
            'italic' => ['*italic*', '/italic/'],
            'nested italic' => ['~~*both*~~', '~/both/~'],
            'nested strike' => ['*~~both~~*', '/~both~/'],
            'HTML deletion' => ['<del>strike</del>', '~strike~'],
            'HTML strike' => ['<s>strike</s>', '~strike~'],
            'escaped literal' => ['a\\*b', 'a\\*b'],
            'HTML break' => ['one<br>two', 'one`<br>`{=html}two'],
            'strike with HTML break' => ['~~x~~<br>y', '~x~`<br>`{=html}y'],
            'HTML break with backtick attribute' => ['a<br title="a`b">c', 'a``<br title="a`b">``{=html}c'],
            'HTML break inside raw code' => [
                '~~x~~<code><br></code><br>y',
                '~x~`<code>`{=html}`<br>`{=html}`</code>`{=html}`<br>`{=html}y',
            ],
            'code span containing an HTML tag' => ['`<code>`', '`<code>`'],
            'plain HTML code tag' => ['<code>x</code>', '`x`'],
            'raw code beside a Markdown code span' => ['<code>x</code> and `y`', '`x` and `y`'],
            'HTML comment' => ['<!-- c --> <code>y</code>', '`<!-- c -->`{=html} `y`'],
            'raw-text tag name in an attribute' => [
                '<span title="<script>">x</span> <code>y</code>',
                '`<span title="<script>">`{=html}x`</span>`{=html} `y`',
            ],
            'tag text inside a script' => [
                '<script>a="<code>";</script><del>z</del>',
                '`<script>`{=html}a=\\"`<code>`{=html}\\";`</script>`{=html}~z~',
            ],
        ];
    }

    #[DataProvider('expansions')]
    public function testGfmExpansionUsesReleasedSpelling(string $input, string $expected): void
    {
        $result = Carve::importDocument("*[A]: {$input}\n\nA\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame("*[A]: {$expected}\n\nA\n", $result->source);
        self::assertSame([], ImportLosses::codes($result));
        self::assertSame('abbreviation', ImportTree::array($result)['children'][1]['children'][0]['type']);
        self::assertSame($expected, ImportTree::array($result)['children'][1]['children'][0]['expansion']);
    }

    /**
     * Outputs of released carve-php 0.1.18 (MarkdownToCarve) for the same definitions.
     *
     * @return array<string, array{string, string}>
     */
    public static function rawTagExpansions(): array
    {
        return [
            'leading script before strike' => ['<script>x</script> ~~s~~', '`<script>`{=html}x`</script>`{=html} ~s~'],
            'leading comment before emphasis' => ['<!-- c --> *i*', '`<!-- c -->`{=html} /i/'],
            'leading div' => ['<div>x</div>', '`<div>`{=html}x`</div>`{=html}'],
            'leading div before strike' => ['<div>x</div> ~~s~~', '`<div>`{=html}x`</div>`{=html} ~s~'],
            'leading table' => ['<table>', '`<table>`{=html}'],
            'leading paragraph tag' => ['<p>x</p>', '`<p>`{=html}x`</p>`{=html}'],
            'processing instruction' => ['<?php x ?> ~~s~~', '`<?php x ?>`{=html} ~s~'],
            'CDATA' => ['<![CDATA[x]]> *i*', '`<![CDATA[x]]>`{=html} /i/'],
            'small beside strike' => ['x <small>y</small> ~~s~~', 'x `<small>`{=html}y`</small>`{=html} ~s~'],
            'image beside emphasis' => ['x <img src="i"> *i*', 'x `<img src="i">`{=html} /i/'],
            'break beside strike' => ['x <br> ~~s~~', 'x `<br>`{=html} ~s~'],
            'trailing self-closing break' => ['x <br/>', 'x `<br/>`{=html}'],
            'ruby' => ['x <ruby>r<rt>t</rt></ruby>', 'x `<ruby>`{=html}r`<rt>`{=html}t`</rt>`{=html}`</ruby>`{=html}'],
            'span' => ['x <span>y</span>', 'x `<span>`{=html}y`</span>`{=html}'],
            'link tag' => ['x <a href="u">y</a>', 'x `<a href="u">`{=html}y`</a>`{=html}'],
            'bold with an attribute' => ['<b class="c">y</b> ~~z~~', '`<b class="c">`{=html}y`</b>`{=html} ~z~'],
            'strike tag' => ['<strike>y</strike> ~~z~~', '`<strike>`{=html}y`</strike>`{=html} ~z~'],
            'uppercase bold' => ['<B>y</B> <del>z</del>', '*y* ~z~'],
            'closer with a space' => ['<b>x</b >', '`<b>`{=html}x`</b >`{=html}'],
            'strike closer with a space' => ['<del>x</del > ~~s~~', '`<del>`{=html}x`</del >`{=html} ~s~'],
            'misnested pair' => ['<b>x<i>y</b></i>', '`<b>`{=html}x`<i>`{=html}y`</b>`{=html}`</i>`{=html}'],
            'unpaired opener' => ['<b>y ~~s~~', '`<b>`{=html}y ~s~'],
            'one pair of two openers' => ['<b><b>y</b>', '`<b>`{=html}*y*'],
            'strike holding a strike' => [
                '<del><b><s>x</s></b></del> <del>~~y~~</del>',
                '`<del>`{=html}*~x~*`</del>`{=html} ~~y~~',
            ],
            'code holding an element and script content' => [
                '<code>~~x~~</code> <script><b>y</b></script>',
                '`<code>`{=html}~x~`</code>`{=html} `<script>`{=html}*y*`</script>`{=html}',
            ],
            'character reference equal to the authored mark' => [
                'x &#xE500; <span>z</span>',
                "x \u{E500} `<span>`{=html}z`</span>`{=html}",
            ],
            'link beside the same tag' => ['[x](u) <a href="u">y</a>', '[x](u) `<a href="u">`{=html}y`</a>`{=html}'],
            'image beside the same tag' => [
                '![m](i.png) <img src="i.png" alt="m" />',
                '![m](i.png) `<img src="i.png" alt="m" />`{=html}',
            ],
        ];
    }

    #[DataProvider('rawTagExpansions')]
    public function testTagsTheImporterCannotReadInlineStayRaw(string $input, string $expected): void
    {
        $result = Carve::importDocument("*[A]: {$input}\n\nA\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame("*[A]: {$expected}\n\nA\n", $result->source);
        self::assertSame([], ImportLosses::codes($result));
    }

    public function testTagLookingAttributeTextAndPrivateUseCharactersStayLiteral(): void
    {
        $attribute = Carve::importDocument("*[A]: <img alt=\"<del>\" src=\"/x\">\n\nA\n", ...Opts::import(['from' => 'gfm']));
        self::assertStringContainsString('<del>', $attribute->source);
        self::assertStringNotContainsString('![~]', $attribute->source);

        $chars = "\u{E000} \u{E001}";
        $literal = Carve::importDocument("*[A]: ~~word~~ {$chars}\n\nA\n", ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[A]: ~word~ {$chars}\n\nA\n", $literal->source);
    }

    public function testUnmatchedAbbrTagsRemainRawAndDecoratedAbbreviationKeepsItsTitleAndClass(): void
    {
        $closer = Carve::importDocument("x </abbr> y\n", ...Opts::import(['from' => 'gfm']));
        self::assertStringContainsString('`</abbr>`{=html}', $closer->source);
        $opener = Carve::importDocument("x <abbr title=\"foo\"> y\n", ...Opts::import(['from' => 'gfm']));
        self::assertStringContainsString('`<abbr title="foo">`{=html}', $opener->source);

        $decorated = Carve::importDocument("*[A]: a\n\n<abbr title=\"a\" class=\"x\">A</abbr>\n", ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[A]: a\n\n[A]{.x abbr=a}\n", $decorated->source);
        self::assertSame(['x'], ImportTree::array($decorated)['children'][1]['children'][0]['attrs']['classes']);
        self::assertSame([], ImportLosses::codes($decorated));
    }

    public function testAdjacentTagAndTextStayOneVisibleWord(): void
    {
        foreach (['a', 'other'] as $title) {
            $result = Carve::importDocument("*[A]: a\n\n<abbr title=\"{$title}\">A</abbr>A\n", ...Opts::import(['from' => 'gfm']));

            self::assertSame("*[A]: a\n\n[A]{abbr={$title}}A\n", $result->source);
            self::assertSame([], ImportLosses::codes($result));
            self::assertSame('text', ImportTree::array($result)['children'][1]['children'][1]['type']);
        }
    }

    public function testNestedInlineCharacterMatchingFallbackStillCountsAsVisible(): void
    {
        foreach (['A[A`foo`](x)A', 'A[`foo`A](x)A'] as $body) {
            $result = Carve::importDocument("*[A]: foo\n\n{$body}\n", ...Opts::import(['from' => 'gfm']));

            self::assertSame("*[A]: foo\n\n{$body}\n", $result->source);
            self::assertSame([], ImportLosses::codes($result));
        }
    }

    public function testAttributedStrikeAndQuotedBreakTextArePreserved(): void
    {
        $cases = [
            '<del class="x">word</del>' => '`<del class="x">`{=html}word`</del>`{=html}',
            '~~x~~<span title="<br>">y</span><br>z' => '~x~`<span title="<br>">`{=html}y`</span>`{=html}`<br>`{=html}z',
            '<del><del class="x">x</del>y</del>' => '~`<del class="x">`{=html}x~y`</del>`{=html}',
            '<del><del>x</del>y</del>' => '`<del>`{=html}~x~y`</del>`{=html}',
            '<script><del>x</del></script>' => '`<script>`{=html}~x~`</script>`{=html}',
        ];
        foreach ($cases as $input => $expected) {
            $result = Carve::importDocument("*[A]: {$input}\n\nA\n", ...Opts::import(['from' => 'gfm']));

            self::assertSame("*[A]: {$expected}\n\nA\n", $result->source);
            self::assertSame([], ImportLosses::codes($result));
        }
    }

    public function testScriptContentReadsAStrikePairAsReleased(): void
    {
        $result = Carve::importDocument(
            '*[A]: <script>const s="</code><del>x</del>";</script>' . "\n\nA\n",
            ...Opts::import(['from' => 'gfm']),
        );

        self::assertSame('*[A]: `<script>`{=html}const s=\\"`</code>`{=html}~x~\\";`</script>`{=html}' . "\n\nA\n", $result->source);
        self::assertSame([], ImportLosses::codes($result));
    }

    public function testMultilineCodeExpansionFollowsReleasedGfmImporter(): void
    {
        // Port of 0.1.18 tests/MarkdownImportFixedPointTest.php::testImportUsesWriterSpellings.
        $cases = [
            '`foo' . "\n" . 'bar`' => '`foo bar`',
            '``foo' . "\n" . 'bar``' => '`foo bar`',
            'before `foo' . "\n" . 'bar` after' => 'before `foo bar` after',
            '[link](/url) `foo' . "\n" . 'bar`' => '[link](/url) `foo bar`',
            '`foo' . "\n" . 'bar` ~~strike~~' => '`foo bar` ~strike~',
            '`&amp;' . "\n" . 'foo`' => '`&amp; foo`',
            '`&#38;' . "\n" . 'foo`' => '`&#38; foo`',
        ];
        foreach ($cases as $input => $expected) {
            $result = Carve::importDocument("*[A]: {$input}\n\nA\n", ...Opts::import(['from' => 'gfm']));

            self::assertSame("*[A]: {$expected}\n\nA\n", $result->source);
            self::assertSame([], ImportLosses::codes($result));
        }
    }

    public function testMultilineCodeExpansionInQuoteAndList(): void
    {
        $cases = [
            "> *[A]: `foo\n> bar`\n> A\n" => "> A\n\n*[A]: `foo bar`\n",
            "- *[A]: `foo\n  bar`\n  A\n" => "- A\n\n*[A]: `foo bar`\n",
        ];
        foreach ($cases as $input => $expected) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

            self::assertSame($expected, $result->source);
            self::assertSame([], ImportLosses::codes($result));
        }
    }

    public function testMultilineCodeOutsideDefinitionKeepsItsContainer(): void
    {
        $input = "```\n*[A]: `foo\nbar`\n```\n";
        self::assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        $indented = "    *[A]: `foo\n    bar`\n";
        self::assertSame("```\n*[A]: `foo\nbar`\n```\n", Carve::importDocument($indented, ...Opts::import(['from' => 'gfm']))->source);
    }

    /**
     * Outputs of carve-js main: a backslash escapes an opener's first backtick and is literal inside a span, and a
     * continuation line loses its initial whitespace.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapedBacktickExpansions(): array
    {
        return [
            'indented continuation line' => ['*[A]: `foo' . "\n" . '   bar`', '*[A]: `foo bar`'],
            'indented quoted continuation line' => ['> *[A]: `x' . "\n" . '>  y`', '>' . "\n\n" . '*[A]: `x y`'],
            'escaped opener' => ['*[A]: \\`foo' . "\n" . 'bar`', '*[A]: \\`foo' . "\n\n" . 'bar`'],
            'escaped opener of a longer run' => ['*[A]: x \\``foo' . "\n" . 'bar`', '*[A]: x \\``foo bar`'],
            'backslash before a closer' => ['*[A]: `foo' . "\n" . 'bar\\`', '*[A]: `foo bar\\`'],
        ];
    }

    #[DataProvider('escapedBacktickExpansions')]
    public function testEscapedBacktickFollowsGfmCodeSpans(string $input, string $expected): void
    {
        $result = Carve::importDocument($input . "\n\nA\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame($expected . "\n\nA\n", $result->source);
    }
}
