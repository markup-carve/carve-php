<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-005, C2-H-021: the lines of a heading below level six have no indent (markup-carve/carve 8682).
 */
final class DeepHeadingDiff8682Test extends TestCase
{
    public function testAHeadingWhoseFirstAndLastLinesWriteNothing(): void
    {
        self::assertStringContainsString(
            "    <div role=\"heading\" aria-level=\"7\">\n<strong>b</strong>\n</div>\n",
            $this->diff("====== `x`{=tex}\n       *b*\n       `y`{=tex}\n"),
        );
    }

    public function testALineThatLeadsWithAnEmSpace(): void
    {
        self::assertStringContainsString(
            "</div>\n\u{2003}<strong>b</strong></div>\n",
            $this->diff("====== a `<div>y</div>`{=html}\n       \u{2003}*b*\n"),
        );
    }

    public function testAContainerWithTheSameAttributes(): void
    {
        self::assertStringContainsString(
            "  <div role=\"heading\" aria-level=\"7\">\n\n  </div>\n",
            $this->diff("{role=heading aria-level=7}\n:::\n:::\n"),
        );
    }

    public function testAContainerThatHoldsARawBlock(): void
    {
        self::assertStringContainsString(
            "  <div role=\"heading\" aria-level=\"7\">\n  <p>x</p>\n  </div>\n",
            $this->diff("{role=heading aria-level=7}\n:::\n``` =html\n<p>x</p>\n```\n:::\n"),
        );
    }

    private function diff(string $new): string
    {
        return Carve::renderDiff(Carve::parse("p\n"), Carve::parse($new), Opts::of(['headingShift' => 1, 'rawHtml' => true]));
    }
}
