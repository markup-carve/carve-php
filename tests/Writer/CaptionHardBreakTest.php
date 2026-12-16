<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CaptionHardBreakTest extends TestCase
{
    public function testTerminalBreakSharesCaptionLineEnding(): void
    {
        $source = "![alt](img)\n^ x\\\nnext\n";
        $expected = "![alt](img)\n^ x\\\n\nnext\n";

        $this->assertSame($expected, Carve::format($source));
        $this->assertSame($expected, Carve::format($expected));
    }

    public function testInternalBreakStillStartsAContinuation(): void
    {
        $source = "| a |\n^ first\\\n  last\\\nnext\n";
        $expected = "| a |\n^ first\\\n  last\\\n\nnext\n";

        $this->assertSame($expected, Carve::format($source));
        $this->assertSame($expected, Carve::format($expected));
    }
}
