<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports the unused-definition assertion in 0.1.18 MarkdownExportCommonMarkSweepTest.
 */
final class MarkdownFootnoteSlugPortTest extends TestCase
{
    public function testUnusedFootnoteHeadingsDoNotTakeGfmSlugs(): void
    {
        $source = "</#H>\n\n[^n]: # H\n\n[^m]: # H\n\ny[^m]\n";
        $expected = "[H](#h)\n\ny[^m]\n\n[^n]: # H\n[^m]: # H\n";

        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
