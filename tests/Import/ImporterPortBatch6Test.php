<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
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
        $source = Carve::importDocument("- one\n\n  - two\n\n  ::: d\n  x\n  :::\n- next\n", ['from' => 'djot'])->source;

        $this->assertSame("- one\n\n  - two\n\n  ::: d\n  x\n  :::\n\n- next\n", $source);
        $this->assertSame(
            "<ul>\n  <li><p>one</p>\n    <ul>\n      <li>two</li>\n    </ul>\n"
            . "    <div class=\"d\">\n      <p>x</p>\n    </div>\n  </li>\n  <li><p>next</p></li>\n</ul>",
            Carve::toHtml($source),
        );
    }

    /**
     * djot.js reads the closing fence of an item's own div as a blank line.
     */
    #[DataProvider('divFenceProvider')]
    public function testDivClosingFenceInAList(string $input, bool $loose): void
    {
        $html = Carve::toHtml(Carve::importDocument($input, ['from' => 'djot'])->source);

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
        $source = Carve::importDocument("``` php [Example]\ncode\n```\n", ['from' => 'djot'])->source;

        $this->assertSame("` php [Example]\ncode\n`\n", $source);
        $this->assertSame("<p><code> php [Example]\ncode\n</code></p>", Carve::toHtml($source));
    }

    public function testFenceInfoWithoutSpaceStillOpensCode(): void
    {
        $this->assertSame("```php\ncode\n```\n", Carve::importDocument("``` php\ncode\n```\n", ['from' => 'djot'])->source);
        $this->assertSame(
            "- a\n\n  ` php [E]\n  code\n  `\n",
            Carve::importDocument("- a\n\n  ``` php [E]\n  code\n  ```\n", ['from' => 'djot'])->source,
        );
    }

    /**
     * 0.1.14 carve-rs src/djot_migrate/attribute_list_tests.rs: classes accumulate across adjacent groups.
     */
    public function testAdjacentClassGroupsKeepBothClasses(): void
    {
        $source = Carve::importDocument("word{class=a}{class=b}\n", ['from' => 'djot'])->source;

        $this->assertSame("[word]{.a .b}\n", $source);
        $this->assertSame('<p><span class="a b">word</span></p>', Carve::toHtml($source));
    }

    #[DataProvider('attributeGroupProvider')]
    public function testAttributeGroupsMergeAsDjotJs(string $input, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($input, ['from' => 'djot'])->source);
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
