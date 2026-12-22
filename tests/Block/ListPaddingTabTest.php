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

    public function testFenceBehindATabStripsItsColumn(): void
    {
        self::assertSame("- %%%\n  a\n  %%%\n", Carve::format("- \t%%%\n\ta"));
        self::assertStringContainsString('<code>a', Carve::render("- \t```\n\ta\n\t```"));
        foreach (["- \t", "1. \t", ":: t\n: \t"] as $prefix) {
            self::assertStringContainsString('<p>a</p>', Carve::render($prefix . "::: |\n\ta\n\t:::"));
        }
    }
}
