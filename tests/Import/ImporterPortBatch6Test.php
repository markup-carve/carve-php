<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1 importer assertions that the 0.2 hub lost: carve-php#6228, #6229, #6231 and #6233.
 */
final class ImporterPortBatch6Test extends TestCase
{
    /**
     * 0.1.18 tests/TestCase/Converter/DjotBlankAfterASubListKeepsTheItemTightTest.php::testStaysWhereDjotLoosensTheList.
     */
    public function testClosedDivAfterASublistLoosensTheList(): void
    {
        $source = Carve::importDocument("- one\n\n  - two\n\n  ::: d\n  x\n  :::\n- next\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("- one\n\n  - two\n\n  ::: d\n  x\n  :::\n\n- next\n", $source);
        $this->assertSame(
            "<ul>\n  <li><p>one</p>\n    <ul>\n      <li>two</li>\n    </ul>\n"
            . "    <div class=\"d\">\n      <p>x</p>\n    </div>\n  </li>\n  <li><p>next</p></li>\n</ul>",
            Carve::render($source),
        );
    }

    /**
     * djot.js reads the closing fence of an item's own div as a blank line.
     */
    #[DataProvider('divFenceProvider')]
    public function testDivClosingFenceInAList(string $input, bool $loose): void
    {
        $html = Carve::render(Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);

        $this->assertSame($loose, str_contains($html, '<p>c</p>'), $html);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function divFenceProvider(): array
    {
        return [
            'closed div, next item' => ["- ::: d\n  x\n  :::\n- c\n", true],
            'unclosed div' => ["- ::: d\n  x\n- c\n", false],
            'sublist after the fence' => ["- ::: d\n  x\n  :::\n  - s\n- c\n", false],
            'div in a quote' => ["- a\n\n  > ::: d\n  > x\n  > :::\n- c\n", true],
            'ordered list' => ["1. ::: d\n   x\n   :::\n2. c\n", true],
        ];
    }

    /**
     * 0.1.18 tests/TestCase/Converter/DjotPhpExtensionImportTest.php::testStrictDjotKeepsExtensionOpenersLiteral.
     */
    public function testStrictDjotKeepsALabeledFenceInline(): void
    {
        $source = Carve::importDocument("``` php [Example]\ncode\n```\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("` php [Example]\ncode\n`\n", $source);
        $this->assertSame("<p><code> php [Example]\ncode\n</code></p>", Carve::render($source));
    }

    public function testFenceInfoWithoutSpaceStillOpensCode(): void
    {
        $this->assertSame(
            "```php\ncode\n```\n",
            Carve::importDocument("``` php\ncode\n```\n", ...Opts::import(['from' => 'djot']))->source,
        );
        $this->assertSame(
            "- a\n\n  ` php [E]\n  code\n  `\n",
            Carve::importDocument("- a\n\n  ``` php [E]\n  code\n  ```\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }

    /**
     * 0.1.18 tests/TestCase/MarkdownToCarveTest.php, provider row `review 9`.
     */
    #[DataProvider('continuedTitleProvider')]
    public function testEscapedDelimiterEndsATitleLine(string $from, string $input, string $title, string $source): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));

        $this->assertStringEndsWith('<p><a href="/u" title="' . $title . '">foo</a></p>', Carve::render($result->tree));
        $this->assertSame($source, $result->source);
        $this->assertContains('import-whitespace-normalized', $result->codes());
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function continuedTitleProvider(): array
    {
        return [
            'review 9' => ['gfm', "[foo]: /u 'a\\'\nb'\n\n[foo]\n", 'a&apos; b', "[foo](/u \"a' b\")\n"],
            'markdown' => ['markdown', "[foo]: /u 'a\\'\nb'\n\n[foo]\n", 'a&apos; b', "[foo](/u \"a' b\")\n"],
            'double quotes' => ['gfm', "[foo]: /u \"a\\\"\nb\"\n\n[foo]\n", 'a&quot; b', "[foo](/u \"a\\\" b\")\n"],
            'parentheses' => ['gfm', "[foo]: /u (a\\)\nb)\n\n[foo]\n", 'a) b', "[foo](/u \"a) b\")\n"],
            'title on its own line' => ['gfm', "[foo]: /u\n'a\\'\nb'\n\n[foo]\n", 'a&apos; b', "[foo](/u \"a' b\")\n"],
            'in a quote' => ['gfm', "> [foo]: /u 'a\\'\n> b'\n\n[foo]\n", 'a&apos; b', ">\n\n[foo](/u \"a' b\")\n"],
            'crlf' => ['gfm', "[foo]: /u 'a\\'\r\nb'\r\n\r\n[foo]\r\n", 'a&apos; b', "[foo](/u \"a' b\")\n"],
        ];
    }

    /**
     * 0.1.18 reads both as CommonMark does: a title that never closes is no title, and a later duplicate is dropped whole.
     */
    public function testEscapeAtTheEndOfAnUnclosedTitle(): void
    {
        $result = Carve::importDocument("[foo]: /u 'a\\'\n\n[foo]\n", ...Opts::import(['from' => 'markdown']));

        $this->assertSame("<p>[foo]: /u 'a'</p>\n<p>[foo]</p>", Carve::render($result->tree));
    }

    public function testDuplicateDefinitionWithAContinuedTitle(): void
    {
        $input = "[foo]: /u 'a\\'\nb'\n[foo]: /v 'c\\'\nd'\n\n[foo]\n";

        $this->assertSame("[foo](/u \"a' b\")\n", Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    /**
     * An autolink in the text of an unclosed title takes the backslash and leaves the delimiter, as outside one.
     */
    #[DataProvider('autolinkEscapes')]
    public function testAutolinkLineEndEscapeBesideAnUnclosedTitle(string $delimiter, string $expected): void
    {
        $open = $delimiter === ')' ? '(' : $delimiter;
        $input = "[z]: /u {$open}a\\{$delimiter}\nhttps://a.com/x\\{$delimiter}\ny\n\n[z]\n";

        $this->assertStringContainsString($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function autolinkEscapes(): array
    {
        return [
            'single quote' => ["'", "[https://a.com/x\\\\](https://a.com/x\\\\)\\'\ny"],
            'double quote' => ['"', "[https://a.com/x\\\\](https://a.com/x\\\\)\\\"\ny"],
            'parenthesis' => [')', "[https://a.com/x\\\\](https://a.com/x\\\\))\ny"],
        ];
    }

    public function testAutolinkWithEscapedParenthesesBesideAnUnclosedTitle(): void
    {
        $input = "[z]: /u 'a\\'\nhttps://a.com/a\\)b\\)\ny\n\n[z]\n";

        $this->assertStringContainsString(
            "[https://a.com/a\\\\)b\\\\](https://a.com/a\\\\\\)b\\\\))\ny",
            Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testLineEndEscapeInAnUnusedDestinationStays(): void
    {
        $input = "[a]: /u\n[x]: /v\\'\ny\n\n[a]\n";

        $this->assertStringEndsWith("[x]: /v'\n", Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testRawHtmlKeepsALineEndEscape(): void
    {
        $input = "<div>\n<script>x = 'it\\'\ny'</script>\n</div>\n\n[a]: /u\n";

        $this->assertStringContainsString("x = 'it\\'\ny'", Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testLineEndEscapesOutsideTitlesStay(): void
    {
        $this->assertSame("text \\'\nmore\n", Carve::importDocument("text \\'\nmore\n", ...Opts::import(['from' => 'gfm']))->source);
        $this->assertSame(
            "```\nx 'a\\'\nb'\n```\n",
            Carve::importDocument("```\nx 'a\\'\nb'\n```\n", ...Opts::import(['from' => 'gfm']))->source,
        );
        // carve#7258: the shortcut reference and its definition keep their CommonMark form.
        $this->assertSame(
            "[foo]\n\n[foo]: /u \"a\\\\\"\n",
            Carve::importDocument("[foo]: /u 'a\\\\'\n\n[foo]\n", ...Opts::import(['from' => 'markdown']))->source,
        );
    }

    /**
     * 0.1.14 carve-rs src/djot_migrate/attribute_list_tests.rs: classes accumulate across adjacent groups.
     */
    public function testAdjacentClassGroupsKeepBothClasses(): void
    {
        $source = Carve::importDocument("word{class=a}{class=b}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("[word]{.a .b}\n", $source);
        $this->assertSame('<p><span class="a b">word</span></p>', Carve::render($source));
    }

    #[DataProvider('attributeGroupProvider')]
    public function testAttributeGroupsMergeAsDjotJs(string $input, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function attributeGroupProvider(): array
    {
        return [
            'shorthand then key' => ["word{.a}{class=b}\n", "[word]{.a .b}\n"],
            'one group keeps the last class key' => ["word{class=a class=b}\n", "[word]{.b}\n"],
            'span' => ["[w]{class=a}{class=b}\n", "[w]{.a .b}\n"],
            'link' => ["[x](/u){class=a}{class=b}\n", "[x](/u){.a .b}\n"],
            'emphasis' => ["_e_{class=a}{class=b}\n", "/e/{.a .b}\n"],
            'empty group between' => ["word{class=a}{}{class=b}\n", "[word]{.a .b}\n"],
            'other keys replace' => ["word{k=1}{k=2}\n", "[word]{k=2}\n"],
            'id and class' => ["word{class=a}{id=x class=b}\n", "[word]{#x .a .b}\n"],
        ];
    }
}
