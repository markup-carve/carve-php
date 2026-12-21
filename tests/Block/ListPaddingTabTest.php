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
}
