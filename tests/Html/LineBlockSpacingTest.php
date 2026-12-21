<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class LineBlockSpacingTest extends TestCase
{
    public function testBidiControlsSeparateWhitespaceRuns(): void
    {
        self::assertSame(
            "<div class=\"line-block\">\n  <p>&nbsp; a</p>\n</div>",
            Carve::render("::: |\n \u{2069} a"),
        );
        self::assertSame(
            "<div class=\"line-block\">\n  <p>x &nbsp;&nbsp;&amp;</p>\n</div>",
            Carve::render("::: |\nx \u{202A}  &\n:::"),
        );
    }
}
