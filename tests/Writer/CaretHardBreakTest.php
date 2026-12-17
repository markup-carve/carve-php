<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CaretHardBreakTest extends TestCase
{
    public function testHardBreakCountsAsContentAfterTextCaret(): void
    {
        foreach (['', "\n", "\nb\n"] as $tail) {
            $expected = '\\^ \\' . ($tail === '' ? "\n" : $tail);
            self::assertSame($expected, Carve::format('^ \\' . $tail));
            self::assertSame($expected, Carve::format($expected));
        }
    }

    public function testAttachedCaptionContinuationKeepsItsCaret(): void
    {
        $source = "![x](u)\n^ abc\n  ^ \\\n";
        self::assertSame($source, Carve::format($source));
    }

    public function testBreakBlocksKeepTheEscapeOnEveryPass(): void
    {
        foreach (['|', '\\'] as $marker) {
            foreach (['', "b\n"] as $line) {
                $source = "::: $marker\n^ \\\n" . $line . ":::\n\nabc\n";
                $expected = str_replace('^ ', '\\^ ', $source);
                self::assertSame($expected, Carve::format($source));
                self::assertSame($expected, Carve::format($expected));
            }
        }
    }

    public function testHeadingContinuationInHardBreakDiv(): void
    {
        $expected = "::: \\\n= a\n  \\^ \\\n:::\n";
        self::assertSame($expected, Carve::format("::: \\\n= a\n  ^ \\\n:::\n"));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testLiteralBackslashBeforeCaptionBreakIsContent(): void
    {
        $source = "::: \\\n![x](u)\n^ text\n  ^ \\\\\n  b\n:::\n\nabc\n";
        $expected = str_replace('  ^ ', '  \\^ ', $source);
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
