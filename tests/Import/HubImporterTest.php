<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markdown, GFM and Djot import through the HTML hub, as carve-js#5074.
 */
final class HubImporterTest extends TestCase
{
    public function testDjotUnclosedCodeKeepsDescriptionParagraphs(): void
    {
        // Port of carve-js 0.1.17 test/a-djot-unclosed-code-in-a-hosted-definition-imports.test.ts.
        $source = self::source("- : `A\n\n    B`\n\n    desc\n", 'djot');
        $this->assertSame("- :: `A`\n  : B`\n\n    desc\n", $source);
        $this->assertSame(
            "<ul>\n  <li>\n    <dl>\n      <dt><code>A</code></dt>\n      <dd>\n"
                . "        <p>B`</p>\n        <p>desc</p>\n      </dd>\n    </dl>\n  </li>\n</ul>",
            Carve::render($source),
        );

        $hosted = [
            "- : `A\n\n    B`\n\n    `d\n    e`",
            "> - : `A\n>\n>     B`\n>\n>     desc",
            "1. : `A\n\n     B`\n\n     desc",
            "::: box\n- : `A\n\n    B`\n\n    desc\n:::",
        ];
        foreach ($hosted as $input) {
            $imported = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
            $this->assertMatchesRegularExpression('/<dd>\s*<p>B`<\/p>\s*<p>/u', Carve::render($imported->source));
            $this->assertSame([], $imported->diagnostics);
        }
    }

    public function testDjotPairedEmptyCodeDoesNotBecomeAnUnmatchedDelimiter(): void
    {
        $this->assertSame("\n", self::source('``', 'djot'));
        $source = self::source("- : a\n\n    B``\n\n    desc", 'djot');
        $this->assertMatchesRegularExpression('/<dd>\s*<p>B<\/p>\s*<p>desc<\/p>/u', Carve::render($source));
    }

    public function testNonOneOrderedMarkerAfterReferenceDefinitionRemainsParagraph(): void
    {
        // carve#7258: the unused definition keeps its CommonMark form.
        $this->assertSame("10\\) y\n\n[a]: /x\n", self::source("[a]: /x\n10) y\n", 'markdown'));
        $this->assertSame("2\\. y\n\n[label]: /destination\n", self::source("[label]: /destination\n2. y\n", 'markdown'));
        $this->assertSame("> 12\\) y\n\n[a]: /x\n", self::source("> [a]: /x\n> 12) y\n", 'markdown'));
        $this->assertSame("- 3\\. y\n\n[a]: /x\n", self::source("- [a]: /x\n  3. y\n", 'markdown'));
        $this->assertSame("```\n[a]: /x\n10) y\n```\n", self::source("```\n[a]: /x\n10) y\n```\n", 'markdown'));
        $this->assertSame(
            "```=html\n<div>\n[a]: /x\n10) y\n</div>\n```\n",
            self::source("<div>\n[a]: /x\n10) y\n</div>\n", 'markdown'),
        );
        $this->assertSame("> ```\n> code\n> ```\n\n2\\. y\n\n[a]: /x\n", self::source("> ```\n> code\n[a]: /x\n2. y\n", 'markdown'));
        $this->assertSame("> ```=html\n> <div>\n> ```\n\n2\\. y\n\n[a]: /x\n", self::source("> <div>\n[a]: /x\n2. y\n", 'markdown'));
        $this->assertSame("- ```\n  code\n  ```\n\n2\\. y\n\n[a]: /x\n", self::source("- ```\n  code\n[a]: /x\n2. y\n", 'markdown'));
    }

    public function testEmptyHubDocumentKeepsTheFinalLineEnding(): void
    {
        foreach (['markdown', 'gfm', 'djot', 'html'] as $format) {
            $this->assertSame("\n", Carve::importDocument('', ...Opts::import(['from' => $format]))->source);
        }
        // carve#7142: an unused GFM definition stays, as in 0.1.18.
        $this->assertSame("[^a]: note\n", Carve::importDocument("[^a]: note\n", ...Opts::import(['from' => 'gfm']))->source);
        $this->assertSame("\n", Carve::importDocument('<input type="checkbox">', ...Opts::import(['from' => 'html']))->source);
        $this->assertSame("\n", Carve::format(''));
    }

    private static function source(string $input, string $from, bool $math = false): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => $from] + ($math ? ['math' => true] : [])))->source;
    }

    public function testMarkdownHeadingAtMinimumDependencyVersion(): void
    {
        $this->assertSame("= Hi\n", self::source("# Hi\n", 'markdown'));
    }

    public function testKeepsARawHtmlBlockAndInlineHtmlRaw(): void
    {
        $this->assertSame(
            "```=html\n<div>\n*a*\n</div>\n```\n\nx `<b>`{=html}y`</b>`{=html}\n",
            self::source("<div>\n*a*\n</div>\n\nx <b>y</b>\n", 'markdown'),
        );
    }

    public function testRestoresARawBlockThatATightListItemReadsInline(): void
    {
        // carve#7129: the block stays a block, as 0.1 read it (0.1 import policy, carve#7048 and carve#7065).
        $this->assertSame("- a\n\n  ```=html\n  <!--x-->\n  ```\n- b\n", self::source("- a\n  <!--x-->\n- b\n", 'markdown'));
        $this->assertSame("- a\n\n  ```=html\n  <div>\n  x\n  ```\n- b\n", self::source("- a\n  <div>\n  x\n- b\n", 'markdown'));
    }

    public function testKeepsTheNoteOfANonAsciiFootnoteLabel(): void
    {
        // carve#7172: the label as written, not the percent-encoded note id.
        $this->assertSame("x[^é]\n\n[^é]: note\n", self::source("x[^é]\n\n[^é]: note\n", 'gfm'));
        $this->assertSame(
            "x[^日本]\n\n[^日本]: note word\n",
            self::source("x[^日本]\n\n[^日本]: note word\n", 'gfm'),
        );
    }

    public function testKeepsAScriptBlockOfGfmRawInsteadOfTagFilteredText(): void
    {
        $this->assertSame("```=html\n<script>a()</script>\n```\n", self::source("<script>a()</script>\n", 'gfm'));
    }

    public function testKeepsATightListTightWhenAnItemHoldsASecondBlock(): void
    {
        $this->assertSame("- a\n\n  > b\n- c\n", self::source("* a\n  > b\n* c\n", 'markdown'));
        $this->assertSame("- a\n\n- b\n", self::source("* a\n\n* b\n", 'markdown'));
    }

    public function testWritesFrontmatterMathAndAnAdmonitionDirective(): void
    {
        $this->assertSame(
            "---\ntitle: a\n---\n\n\$`x` and\n\n\$\$`\\sum`\n\n::: note \"Head\"\nbody\n:::\n",
            self::source("---\ntitle: a\n---\n\n\$x\$ and\n\n\$\$\n\\sum\n\$\$\n\n:::note[Head]\nbody\n:::\n", 'markdown', true),
        );
    }

    public function testReadsTomlFrontmatterAndLeavesAnUnclosedFenceToMarkdown(): void
    {
        $this->assertSame("---toml\na = 1\n---\n\nx\n", self::source("+++\na = 1\n+++\nx\n", 'markdown'));
        $this->assertSame("***\n\na\n", self::source("---\na\n", 'markdown'));
    }

    public function testSkipsALeadingByteOrderMarkBeforeTheFrontmatterFence(): void
    {
        foreach (['markdown', 'gfm'] as $format) {
            $this->assertSame("---\nx: y\n---\n\nz\n", self::source("\u{FEFF}---\nx: y\n---\nz\n", $format));
            $this->assertSame("---toml\na = 1\n---\n\nz\n", self::source("\u{FEFF}+++\r\na = 1\r\n+++\r\nz\r\n", $format));
            $this->assertSame("***\n\na\n", self::source("\u{FEFF}---\na\n", $format));
            $this->assertSame("z\n", self::source("\u{FEFF}z\n", $format));
        }
    }

    public function testReadsMathWithTheZeroOneRules(): void
    {
        // carve#7155: inline `$$...$$` is display math and no `$$` fence ends the paragraph, as 0.1 read it.
        $this->assertSame("\$\$`a b` and \$`c`\n", self::source("\$\$ a b \$\$ and \$c\$\n", 'markdown', true));
        $this->assertSame("\$5\n", self::source("\\\$5\n", 'markdown'));
        $this->assertSame("a \$ b\n", self::source("a \$ b\n", 'markdown'));
        $this->assertSame("\$\$`x\ny`\$\nafter\n", self::source("\$\$\nx\ny\n\$\$\$\nafter\n", 'markdown', true));
    }

    public function testReadsNestedContainerDirectivesAndTheirAttributes(): void
    {
        $this->assertSame(
            "{#a .x}\n:::: warning\nout\n\n{.y}\n::: box\nin\n:::\n::::\n",
            self::source("::::warning{#a .x}\nout\n\n:::box{.y}\nin\n:::\n::::\n", 'markdown'),
        );
        // As in micromark, the outer directive is asked first, so the first closing run closes it.
        $this->assertSame(
            "{#a .x}\n:::: warning\nout\n\n{.y}\n::: box\nin\n:::\n::::\n\n\\:::\n",
            self::source(":::warning{#a .x}\nout\n\n:::box{.y}\nin\n:::\n:::\n", 'markdown'),
        );
        $this->assertSame("\\:::name{bad\n", self::source(":::name{bad\n", 'markdown'));
    }

    public function testReadsAGfmFootnoteWithoutThePointerAtTheNotesLabel(): void
    {
        $this->assertSame("x[^1]\n\n[^1]: note\n", self::source("x[^1]\n\n[^1]: note\n", 'gfm'));
    }

    public function testReadsAGithubAlertAsAnAdmonition(): void
    {
        $this->assertSame("::: note\nhi\n:::\n", self::source("> [!NOTE]\n> hi\n", 'gfm'));
        $this->assertSame("::: danger\nx\n:::\n", self::source("> [!CAUTION]\n> x\n", 'gfm'));
        $this->assertSame("> [!NOTE]\n> hi\n", self::source("> [!NOTE]\n> hi\n", 'markdown'));
    }

    public function testKeepsAZeroStartAndRawContentOfDjot(): void
    {
        $this->assertSame("{start=0}\n. a\n. b\n", self::source("0. a\n1. b\n", 'djot'));
        $this->assertSame(
            "`<a>`{=html} and\n\n```=latex\n\\x\n```\n",
            self::source("`<a>`{=html} and\n\n``` =latex\n\\x\n```\n", 'djot'),
        );
    }

    /**
     * djot.js 0.3.2 decides a Djot autolink: an email when the content matches `[^:]@`, else a URL when it matches
     * `[a-zA-Z]:` (carve-php#5706, #5707). An email with its own scheme keeps it, correcting djot.js#162 (carve#7213).
     * Outputs as carve-js writes them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotAutolinkProvider(): array
    {
        return [
            'scheme with an at sign' => ["a <mailto:a@b> b\n", "a <mailto:a@b> b\n"],
            'url scheme with an at sign' => ["<http://x@y>\n", "<http://x@y>\n"],
            'tel with an at sign' => ["<tel:a@b.c>\n", "<tel:a@b.c>\n"],
            'email without a dot' => ["a <a@b> b\n", "a [a@b](mailto:a@b) b\n"],
            'email with a query' => ["<a@b?subject=x>\n", "[a@b?subject=x](mailto:a@b?subject=x)\n"],
            'colon right before the at sign' => ["<a:@b>\n", "[a:\\@b](a:@b)\n"],
            'scheme not at the start' => ["<1a:b>\n", "[1a:b](1a:b)\n"],
            'quoted local part' => ["<\"a\"@c.d>\n", "[\\\"a\\\"\\@c.d](mailto:\"a\"@c.d)\n"],
            'attributes after the email' => ["<a@b>{.c}\n", "[a@b](mailto:a@b){.c}\n"],
            'two in a row' => ["<a@b><c:d>\n", "[a@b](mailto:a@b)[c:d](c:d)\n"],
        ];
    }

    #[DataProvider('djotAutolinkProvider')]
    public function testLinksADjotAutolinkAsDjotJsDoes(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    /**
     * djot.js closes a `[` only with a `]` before `(`, `[` or `{`; a closing emphasis or quote drops the `[` inside it
     * (carve#6665). Outputs as carve-js next2 renders them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotBracketProvider(): array
    {
        return [
            'lone bracket in link text' => ["[a [b] c](x)\n", "<p>[a <a href=\"x\">b] c</a></p>\n"],
            'lone bracket in image text' => ["![a [b] c](x)\n", "<p>![a <a href=\"x\">b] c</a></p>\n"],
            'lone bracket in reference text' => ["[a [b] c][r]\n\n[r]: /u\n", "<p>[a <a href=\"/u\">b] c</a></p>\n"],
            'bracket closed before a link' => ["x [a] [b](y) z\n", "<p>x [a] <a href=\"y\">b</a> z</p>\n"],
            'span inside link text' => ["[a [b]{.k} c](x)\n", "<p><a href=\"x\">a <span class=\"k\">b</span> c</a></p>\n"],
            'bracket inside emphasis' => ["[a _[b]_ c](x)\n", "<p><a href=\"x\">a <em>[b]</em> c</a></p>\n"],
            'bracket inside quotes' => ["[a \"[b]\" c](x)\n", "<p><a href=\"x\">a “[b]” c</a></p>\n"],
            'opener after a closed delimiter' => ["[a [*b*~](x)\n", "<p>[a <a href=\"x\"><strong>b</strong>~</a></p>\n"],
            'lone bracket before a link closer' => ["[a] b](x)\n", "<p><a href=\"x\">a] b</a></p>\n"],
        ];
    }

    #[DataProvider('djotBracketProvider')]
    public function testClosesADjotBracketAsDjotJsDoes(string $input, string $html): void
    {
        $this->assertSame($html, Carve::render(Opts::doc(self::source($input, 'djot'))) . "\n");
    }

    /**
     * After `][` the link text closes only with its label, at the `]` that finds it as the last open `[`; an empty label
     * takes the link's text content; `]{` closes a span with or without attributes (carve#6665). Sources as carve-js
     * next2 writes them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotReferenceBracketProvider(): array
    {
        return [
            'label that never closes' => ["[a][[b]\n", "\\[a]\\[[b]\n"],
            'label holding a link' => ["[a][b[c]](x) d]\n\n[b[c]](x) d]: /u\n", "\\[a]\\[b\\[c]](x) d]\n\n\\[b[c\\]](x) d]: /u\n"],
            'label holding verbatim' => ["[a][b `]` c]\n\n[b `]` c]: /u\n", "\\[a][b \\`]` c]\n\n[b `]` c]: /u\n"],
            'collapsed label with a bracket' => ["][r]][](x)\n\n[r]: y\n", "][r\\]][](x)\n"],
            'collapsed label with an escape' => ["[a \\[b][]\n\n[a [b]: /u\n", "[a \\[b](/u)\n"],
            'span before a failed attribute' => ["[r]{=x}\n", "[r]{}{=x}\n"],
            'span before emphasis in braces' => ["[a]{_b_}\n", "[a]{}/b/\n"],
        ];
    }

    #[DataProvider('djotReferenceBracketProvider')]
    public function testClosesADjotReferenceLabelAsDjotJsDoes(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    /**
     * djot.js ends a list marker at any white space, glues no attributes to it, and reads only `[ ]`, `[x]` and `[X]`
     * one space after a bullet as a task box (carve-php#5972). Sources as carve-js next2 writes them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotListMarkerProvider(): array
    {
        return [
            'span after a bullet' => ["- [r]{.c}\n", "- [r]{.c}\n"],
            'attributes on an ordered marker' => ["1.{.c}\n", "[1.]{.c}\n"],
            'attributes on a roman marker' => ["(x){.c}\n", "[(x)]{.c}\n"],
            'failed block on a bullet' => ["-{=x}\n", "-{=x}\n"],
            'other task character' => ["- [-] a\n", "- \\[-] a\n"],
            'attributes on a task box' => ["- [ ]{.c} a\n", "- [ ]{.c} a\n"],
            'tab after a bullet' => ["-\ta\n", "- a\n"],
            'tab after a task box' => ["- [ ]\ta\n", "- [ ] a\n"],
            'tab before a task box' => ["-\t[ ] a\n", "- \\[ ] a\n"],
            'tab after an ordered marker' => ["1)\tb\n", "1) b\n"],
            'box text after an uppercase marker' => ["A. [x] y\n", "A.  \\[x] y\n"],
            'box text after a roman marker' => ["- a\n\nII. [ ] y\n", "- a\n\nII.  \\[ ] y\n"],
        ];
    }

    /**
     * djot.js keeps a single roman letter open as roman or alphabetic until a later item of the list narrows it, and
     * reads it as roman at the end of the list (carve#6696). Sources as carve-js next2 writes them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotRomanOrAlphaProvider(): array
    {
        return [
            'alpha after a continuation paragraph' => ["i. one\n\n   more\n\nj. two\n", "{start=9}\na. one\n\n   more\n\nb. two\n"],
            'alpha after a nested list' => ["i. one\n\n   - sub\n\nj. two\n", "{start=9}\na. one\n   - sub\nb. two\n"],
            'alpha after a lazy line' => ["i. one\nlazy\nj. two\n", "{start=9}\na. one\n   lazy\nb. two\n"],
            'alpha after an ambiguous item' => ["i. one\nv. two\nj. three\n", "{start=9}\na. one\nb. two\nc. three\n"],
            'roman before a decimal list' => ["(I) one\n\n(1) two\n", "I.  one\n. two\n"],
            'roman before a lowercase item' => ["I. one\ni. two\n", "I.  one\ni. two\n"],
            'roman by a later numeral' => ["i. one\nii. two\n", "i. one\nii. two\n"],
            'roman before a heading' => ["i. one\n# h\nj. two\n", "i. one\n\n= h\n\nj. two\n"],
            'roman before a line after a fence' => ["i. ```\n   code\n   ```\nlazy\nj. two\n", "i. ```\n   code\n   ```\n\nlazy\nj. two\n"],
            'alpha after a heading item' => ["i. # h\nlazy\nj. two\n", "{start=9}\na. = h\n     lazy\nb. two\n"],
            'alpha after inline code' => ["i. ``` foo ```\nlazy\nj. two\n", "{start=9}\na. ` foo `\n   lazy\nb. two\n"],
            'roman after a fence in a nested item' => [
                "i. one\n\n   - ```\n     code\n     ```\nlazy\nj. two\n",
                "i. one\n   - ```\n     code\n     ```\n\nlazy\nj. two\n",
            ],
            'alpha after an unclosed fence' => ["i. ```\n   c\nj. two\n", "{start=9}\na. ```\n   c\n   ```\nb. two\n"],
        ];
    }

    #[DataProvider('djotRomanOrAlphaProvider')]
    public function testSettlesARomanOrAlphaDjotMarkerAsDjotJsDoes(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    #[DataProvider('djotListMarkerProvider')]
    public function testReadsADjotListMarkerAsDjotJsDoes(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    /**
     * djot.js retains an image with an undefined reference as unresolved source (carve#6975).
     * Sources as carve-js writes them.
     *
     * @return array<string, array{string, string}>
     */
    public static function djotUndefinedImageProvider(): array
    {
        return [
            'alone' => ["![a][r]\n", "![a][r]\n"],
            'in text' => ["x ![a][r] y\n", "x ![a][r] y\n"],
            'with attributes' => ["![a][r]{.c}\n", "![a][r]{.c}\n"],
            'with its own src and alt' => ["![a][r]{src=foo alt=bar}\n", "![a][r]{alt=bar}\n\n[r]: foo\n"],
            'collapsed label' => ["![a][]\n", "![a][]\n"],
            'defined with an empty destination' => ["![a][b]\n\n[b]:\n", "![a]()\n"],
        ];
    }

    #[DataProvider('djotUndefinedImageProvider')]
    public function testReadsADjotImageWithAnUndefinedReferenceAsDjotJsDoes(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    /**
     * djot.js gives an image the text of its content as alt: escapes, code, nested images and line breaks included.
     */
    public function testWritesADjotImageAltAsDjotJsDoes(): void
    {
        $this->assertSame("![a\nc](x)\n", self::source("![a\nc](x)\n", 'djot'));
        $this->assertSame("![a \\[b c](x)\n", self::source("![a \\[b c](x)\n", 'djot'));
        $this->assertSame("![a c i](x)\n", self::source("![a `c` ![i](j)](x)\n", 'djot'));
    }

    public function testKeepsDjotAbbreviationLookingText(): void
    {
        $this->assertSame("\\*[ab]: meaning\n\\^ cap\n", self::source("*[ab]: meaning\n^ cap\n", 'djot'));
        $this->assertSame("\\*[ab]: one\n\\*[cd]: two\n\\^ cap\n", self::source("*[ab]: one\n*[cd]: two\n^ cap\n", 'djot'));
        $this->assertSame("HTML x\n\n\\*[HTML]: h\n", self::source("HTML x\n\n*[HTML]: h\n", 'djot'));
        $this->assertSame("- a\n  *[ab]: meaning\n", self::source("- a\n*[ab]: meaning\n", 'djot'));
        $this->assertSame("> a\n> *[ab]: meaning\n", self::source("> a\n*[ab]: meaning\n", 'djot'));
        $this->assertSame("> a\n> *[ab]: meaning\n", self::source("> a\n>   *[ab]: meaning\n", 'djot'));
        $this->assertSame("- *[ab]: meaning\n", self::source("- *[ab]: meaning\n", 'djot'));
        $this->assertSame("```\n*[ab]: meaning\n```\n", self::source("```\n*[ab]: meaning\n```\n", 'djot'));
    }

    public function testKeepsDjotAbbreviationLookingTextPastTheLibraryPatternLimit(): void
    {
        $definitions = '';
        for ($i = 1; $i <= 5000; $i++) {
            $definitions .= '*[K-' . $i . "]: v\n";
        }

        $input = "HTML x\n\n" . $definitions . "*[HTML]: h\n";
        // 0.1.18 escaped every line; 0.2 writes the same text without escapes when the first key contains a hyphen.
        $expected = "HTML x\n\n" . $definitions . "*[HTML]: h\n";
        $this->assertSame($expected, self::source($input, 'djot'));
    }

    public function testDjotAbbreviationLookingStrongTextStillPairs(): void
    {
        $this->assertSame("*\\[ab]: meaning*\n", self::source("*[ab]: meaning*\n", 'djot'));
        foreach (["*[ab]: meaning*\n", "- *[ab]: meaning*\n", "> *[ab]: meaning*\n"] as $input) {
            $source = self::source($input, 'djot');
            $this->assertStringContainsString('<strong>[ab]: meaning</strong>', Carve::render($source));
        }
    }

    public function testDjotAbbreviationMarkerKeepsSourceOffsets(): void
    {
        $input = "\x1F\n*[ab]: meaning\n\n{.x}\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $this->assertSame('import-attribute-dropped', $result->diagnostics[0]->code->value);
        $this->assertSame(strpos($input, '{.x}'), $result->diagnostics[0]->range?->startOffset);
    }

    public function testDjotAbbreviationMarkerDoesNotRewriteHtmlTags(): void
    {
        $controls = '';
        for ($byte = 1; $byte <= 31; $byte++) {
            if ($byte !== 9 && $byte !== 10 && $byte !== 13) {
                $controls .= chr($byte);
            }
        }
        $source = self::source($controls . "\n\n*[ab]: meaning\n", 'djot');
        $this->assertStringContainsString('\\*[ab]: meaning', $source);
        $this->assertStringNotContainsString('```=html', $source);
        $this->assertStringContainsString(
            "- a\n  *[ab]: meaning\n",
            self::source($controls . "\n\n- a\n*[ab]: meaning\n", 'djot'),
        );
    }

    public function testWritesOnlyAnAuthoredDjotHeadingId(): void
    {
        $this->assertSame("= Head\n\ntext\n", self::source("# Head\n\ntext\n", 'djot'));
        $this->assertSame("{#mine}\n= Head\n", self::source("{#mine}\n# Head\n", 'djot'));
    }

    public function testReportsNoWhitespaceNormalizationForTheLibrariesLineBreaks(): void
    {
        $this->assertSame([], Carve::importDocument("- a\n- b\n", ...Opts::import(['from' => 'djot']))->diagnostics);
        $this->assertSame([], Carve::importDocument("> a\n> b\n", ...Opts::import(['from' => 'markdown']))->diagnostics);
    }

    /**
     * carve#6638, carve#6639: a destination with whitespace is written as is and reported; a title with line breaks
     * folds them to spaces and only the title is reported (C2-I-067, C2-I-069, C2-W-117).
     */
    public function testKeepsTheLinkTailAndReportsWhatCarveCannotSpell(): void
    {
        $djot = Carve::importDocument("[closed](hello *a\nb*)\n", ...Opts::import(['from' => 'djot']));
        // carve#7126: the Djot destination is percent-encoded as carve-js does.
        $this->assertSame("[closed](hello%20*ab*)\n", $djot->source);
        $this->assertSame([], array_map(static fn ($d): string => $d->code->value, $djot->diagnostics));

        $markdown = Carve::importDocument("[foo]: /url '\ntitle\nline1\nline2\n'\n\n[foo]\n", ...Opts::import(['from' => 'markdown']));
        $this->assertSame("[foo](/url \" title line1 line2 \")\n", $markdown->source);
        $this->assertSame(['import-whitespace-normalized'], array_map(static fn ($d): string => $d->code->value, $markdown->diagnostics));
        $this->assertSame('<p><a href="/url" title=" title line1 line2 ">foo</a></p>', Carve::render($markdown->source));
    }

    public function testBracesAnEmphasisAroundALinkWhoseTailReadsAsText(): void
    {
        $result = Carve::importDocument('<p><em><a href="/u(r)l x">txt</a></em></p>');
        // carve#7509: an import spells the space, so the writer gets that destination in a supplied tree.
        $this->assertSame("/[txt](/u(r)l%20x)/\n", $result->source);
        $supplied = ImportTree::array($result);
        $supplied['children'][0]['children'][0]['children'][0]['href'] = '/u(r)l x';
        $this->assertSame("{/[txt](/u(r)l x)/}\n", Carve::writeWithDiagnostics(Opts::doc($supplied))->source);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function entries(): array
    {
        return [
            'markdown' => ['markdown', "# Hi *there*\n", "= Hi /there/\n"],
            'gfm' => ['gfm', "~~gone~~\n", "{-gone-}\n"],
            'djot' => ['djot', "_hi_ *there*\n", "/hi/ *there*\n"],
            'html' => ['html', '<p><em>hi</em></p>', "/hi/\n"],
            'Laravel example' => ['markdown', "**bold**\n", "*bold*\n"],
        ];
    }

    #[DataProvider('entries')]
    public function testImportsAndWritesTheSourceWithTheEngineWriter(string $from, string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));
        $this->assertSame($expected, $result->source);
        $this->assertSame('document', $result->tree->type()->value);
    }

    public function testRefusesAnUnknownFormatOrOption(): void
    {
        $refused = [['from' => 'textile'], ['from' => 'markdown', 'adapter' => 'word'], ['from' => 'gfm', 'strictLosses' => 'yes']];
        foreach ($refused as $options) {
            try {
                Carve::importDocument('a', ...Opts::import($options));
                $this->fail('no CarveOptionError for ' . json_encode($options));
            } catch (CarveOptionError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStrictLossesMakesEachLossAnError(): void
    {
        $result = Carve::importDocument("[a](javascript:x)\n", ...Opts::import(['from' => 'markdown', 'strictLosses' => true]));
        $this->assertNotSame([], $result->diagnostics);
        foreach ($result->diagnostics as $entry) {
            $this->assertSame('error', $entry->severity->value);
            $this->assertNull($entry->range);
        }
    }

    public function testAllowLossesAndMaxLossesReachTheHtmlImporter(): void
    {
        $input = "[a](javascript:x) [b](javascript:y)\n";
        $allowed = Carve::importDocument($input, ...Opts::import(['from' => 'markdown', 'allowLosses' => ['import-destination-denied']]));
        $this->assertSame([], $allowed->diagnostics);
        $capped = Carve::importDocument($input, ...Opts::import(['from' => 'markdown', 'maxLosses' => 1]));
        $this->assertCount(1, $capped->diagnostics);
        $this->assertSame(1, $capped->suppressedDiagnostics);
    }

    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function djotDestinations(): array
    {
        return [
            'denied image is the only item content' => ["- ![](data:x)\n", "- %%\n", ['import-destination-denied']],
            'denied link keeps its text' => ["[l](data:y)\n", "l\n", ['import-destination-denied']],
            'denied image with alt' => ["a ![x](javascript:alert(1)) c\n", "a x c\n", ['import-destination-denied']],
            'denied reference link in a quote' => ["> [t][r]\n>\n> [r]: vbscript:x\n", "> t\n", ['import-destination-denied']],
            'denied autolink' => ["<javascript:x>\n", "javascript:x\n", ['import-destination-denied']],
            'allowed link' => ["[l](https://e.com)\n", "[l](https://e.com)\n", []],
        ];
    }

    /**
     * carve-php#5698, C2-M-051, C2-M-082: the library does not blank a Djot destination, so a denied one is reported.
     *
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('djotDestinations')]
    public function testReportsADeniedDjotDestination(string $input, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $this->assertSame($codes, array_values(array_unique(array_map(static fn ($d): string => $d->code->value, $result->diagnostics))));
    }

    /**
     * @return array<string, array{string, string, string, array<string>}>
     */
    public static function emptiedItems(): array
    {
        return [
            'denied image is the only content' => ["- ![](data:x)\n", 'markdown', "- %%\n", ['import-destination-denied']],
            'denied image under gfm' => ["- ![](javascript:x)\n", 'gfm', "- %%\n", ['import-destination-denied']],
            'bare marker' => ["-\n", 'markdown', "- %%\n", []],
            'second item empty' => ["- a\n-\n", 'markdown', "- a\n- %%\n", []],
            'ordered' => ["1.\n", 'markdown', ". %%\n", []],
            'in a quote' => ["> -\n", 'markdown', "> - %%\n", []],
            'nested' => ["- - ![](data:x)\n", 'markdown', "- - %%\n", ['import-destination-denied']],
            'djot description' => [": t\n\n", 'djot', ":: t\n: %%\n", []],
        ];
    }

    /**
     * carve#6428, C2-A-186, C2-W-057: an item the library leaves empty is written as a marker plus a comment.
     *
     * @param string $input
     * @param string $from
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('emptiedItems')]
    public function testWritesAnEmptiedItemAsAMarkerAndAComment(string $input, string $from, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));
        $this->assertSame($expected, $result->source);
        $losses = array_filter($result->diagnostics, static fn ($d): bool => $d->channel->value !== 'import-assessment');
        $this->assertSame($codes, array_values(array_unique(array_map(static fn ($d): string => $d->code->value, $losses))));
    }

    public function testCommandLineImportsEachHubFormat(): void
    {
        foreach (['markdown' => "*a*\n", 'gfm' => "~~a~~\n", 'djot' => "_a_\n"] as $from => $input) {
            $in = fopen('php://memory', 'r+');
            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            $this->assertNotFalse($in);
            $this->assertNotFalse($out);
            $this->assertNotFalse($err);
            fwrite($in, $input);
            rewind($in);
            $this->assertSame(0, Command::main(['import', '--from=' . $from], $in, $out, $err));
            rewind($out);
            $this->assertSame($from === 'gfm' ? "{-a-}\n" : "/a/\n", stream_get_contents($out));
        }
    }

    public function testDjotAttributesRespectEscapedRunAndRejectBareSpecifier(): void
    {
        $cases = [
            "a\\]{.c}\n" => "[a\\]]{.c}\n",
            "{=x}\\]{.c}\n" => "\\{=x}[\\]]{.c}\n",
            "(x)\\]{.c}\n" => "[(x)\\]]{.c}\n",
            "a{x}\n" => "a{x}\n",
        ];
        foreach ($cases as $input => $expected) {
            $this->assertSame($expected, self::source($input, 'djot'), $input);
        }
    }
}
