<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 strict safe-mode attribute policy restored by carve-php#6239.
 */
final class StrictStylePortTest extends TestCase
{
    public function testStrictStylePolicyKeepsSafeDataAttributes(): void
    {
        // 0.1 test: Extension/TabsExtensionTest::testWrapperAttributesUseSafeModeFiltering.
        $source = "{style=\"color:red\" data-ok=\"1\"}\n:::\nContent.\n:::";
        $expected = "<div data-ok=\"1\">\n  <p>Content.</p>\n</div>";
        self::assertSame($expected, Carve::render($source, ...Opts::render(['stripAuthoredStyle' => true])));
        self::assertSame($expected, Carve::render(Carve::parse($source), null, new PhpRender(stripAuthoredStyle: true)));
        self::assertStringContainsString('style="color:red"', Carve::render($source));
    }

    public function testGeneratedAlignmentStaysWhenAuthoredStyleGoes(): void
    {
        $source = "{align=center style=\"color:red\" data-id=\"a\"}\n= Heading";
        $html = Carve::render($source, ...Opts::render(['stripAuthoredStyle' => true]));
        self::assertStringContainsString('style="text-align: center;" data-id="a"', $html);
        self::assertStringNotContainsString('color:red', $html);
    }

    public function testTabsWrapperUsesStrictStylePolicy(): void
    {
        // 0.1 test: Extension/TabsExtensionTest::testWrapperAttributesUseSafeModeFiltering.
        $source = "{style=\"color:red\" data-ok=\"1\"}\n:::: tabs\n::: tab \"Tab\"\nContent.\n:::\n::::\n";
        $options = ['extensions' => [Tabs::bundle(TabsMode::Css)], 'stripAuthoredStyle' => true];
        $html = Carve::render($source, ...Opts::render($options));
        self::assertStringContainsString('<div class="tabs" data-ok="1"', $html);
        self::assertStringNotContainsString('color:red', $html);
    }

    public function testListTableFiltersAuthoredStyleAndKeepsGeneratedAlignment(): void
    {
        $source = "{style=\"color:red\" data-root=\"a\"}\n::: list-table\n"
            . "- -{style=\"color:blue\" align=right data-cell=\"b\"} a\n:::\n";
        $html = Carve::render($source, ...Opts::render([
            'extensions' => [ListTable::bundle()],
            'stripAuthoredStyle' => true,
        ]));
        self::assertStringContainsString('<table data-root="a">', $html);
        self::assertStringContainsString('<td style="text-align: right;" data-cell="b">a</td>', $html);
        self::assertStringNotContainsString('color:', $html);
    }

    public function testCliStrictStyleFlag(): void
    {
        $in = fopen('php://temp', 'w+');
        $out = fopen('php://temp', 'w+');
        $err = fopen('php://temp', 'w+');
        fwrite($in, "{style=\"color:red\" data-ok=\"1\"}\n:::\nContent.\n:::\n");
        rewind($in);
        self::assertSame(0, Command::main(['render', '--strip-authored-style', '-'], $in, $out, $err));
        rewind($out);
        self::assertSame("<div data-ok=\"1\">\n  <p>Content.</p>\n</div>\n", stream_get_contents($out));
    }
}
