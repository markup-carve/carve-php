<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ListPaddingTabTest extends TestCase
{
    public function testAlignedParagraphClosesInnerItem(): void
    {
        foreach (["\t", '    '] as $indent) {
            $source = "- \t- {#a}\n" . $indent . 'x';
            self::assertSame(
                "<ul>\n  <li>\n    <ul>\n      <li>{#a}</li>\n    </ul>\n    <p>x</p>\n  </li>\n</ul>",
                Carve::render($source),
            );
            self::assertSame('unattached-block-attribute', Carve::lint($source)[0]->code->value);
        }
        self::assertStringContainsString('<p id="a">x</p>', Carve::render("- \t- {#a}\n     x"));
    }

    public function testBreakAfterNestedList(): void
    {
        foreach (["- \t", "1. \t", "- [x] \t"] as $prefix) {
            $source = $prefix . "- a\n" . ($prefix === "- [x] \t" ? "\t\t" : "\t") . '***';
            self::assertStringContainsString("</ul>\n    <hr>", Carve::render($source));
        }
    }

    public function testHeadingBehindATabEndsAtItsColumn(): void
    {
        foreach (["\t", '    '] as $indent) {
            foreach (['= a', '# a'] as $heading) {
                self::assertSame(
                    "<ul>\n  <li>\n    <h1 id=\"a\">a</h1>\n    <p>b</p>\n  </li>\n</ul>",
                    Carve::render("- \t" . $heading . "\n" . $indent . 'b'),
                );
            }
        }
        self::assertSame("- = a\n\n  b\n", Carve::format("- \t= a\n\tb"));
        self::assertStringContainsString("a\nb</h1>", Carve::render("- \t= a\n     b"));
    }

    public function testTabInAMarkerCountsToItsTabStop(): void
    {
        $item = "-{title=\"a\tb\"} = x\n" . str_repeat(' ', 16);
        self::assertStringContainsString("<h1 id=\"x\">x</h1>\n    <p>y</p>", Carve::render($item . 'y'));
        self::assertStringContainsString("x\ny</h1>", Carve::render($item . ' y'));
        self::assertStringContainsString("x</h1>\n      <p>y", Carve::render("a[^ab\tc]\n\n[^ab\tc]: = x\n" . str_repeat(' ', 12) . 'y'));
        self::assertStringContainsString("x\ny</h1>", Carve::render("a[^ab\tc]\n\n[^ab\tc]: = x\n" . str_repeat(' ', 13) . 'y'));
    }

    public function testFormatKeepsWhatStandsBehindATabInAMarker(): void
    {
        foreach (["%%%\n@y\n  %%%", "```\n@  y\n@```", "= x\n@ y", ":: t\n@: d"] as $block) {
            $source = "-{title=\"ä\tb\"} " . str_replace('@', str_repeat(' ', 16), $block);
            self::assertSame(Carve::render($source), Carve::render(Carve::format($source)), $source);
        }
    }

    public function testFormatKeepsAQuotedBlockBehindATabInAMarker(): void
    {
        foreach (["%%%\n@>   y\n@> %%%", "```\n@>   y\n@> ```", "> ```\n@> >   y\n@> > ```", "- x\n@>\n@>   y"] as $block) {
            $source = "- -{title=\"ä\t\"} > " . str_replace('@', '    ', $block);
            self::assertSame(Carve::render($source), Carve::render(Carve::format($source)), $source);
        }
    }

    public function testFenceBehindATabStripsItsColumn(): void
    {
        self::assertSame("- %%%\n  a\n  %%%\n", Carve::format("- \t%%%\n\ta"));
        self::assertStringContainsString('<code>a', Carve::render("- \t```\n\ta\n\t```"));
        foreach (["- \t", "1. \t", ":: t\n: \t"] as $prefix) {
            self::assertStringContainsString('<p>a</p>', Carve::render($prefix . "::: |\n\ta\n\t:::"));
        }
    }

    /**
     * C2-B-004, C2-B-154: the heading stands at column four, so a line at that column does not continue it.
     */
    public function testLineAtTheHeadingColumnEndsTheHeading(): void
    {
        foreach (["\t", '    '] as $indent) {
            $source = "- \t= a\n" . $indent . 'b';
            self::assertSame("<ul>\n  <li>\n    <h1 id=\"a\">a</h1>\n    <p>b</p>\n  </li>\n</ul>", Carve::render($source));
            self::assertSame("- = a\n\n  b\n", Carve::format($source));
        }
        self::assertStringContainsString("<h1 id=\"a-b\">a\nb</h1>", Carve::render("- \t= a\n     b"));
    }

    /**
     * C2-B-029: a body line loses the column of its opener, through the tab.
     */
    public function testBodyLineLosesTheOpenerColumn(): void
    {
        self::assertSame("- %%%\n  a\n  %%%\n", Carve::format("- \t%%%\n\ta"));
        self::assertStringContainsString("<code>a\n</code>", Carve::render("- \t```\n\ta\n\t```"));
    }
}
