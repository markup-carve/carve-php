<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 VisibleFootnoteHeadingsTest: heading targets follow the visited order of footnote bodies, and a
 * heading in an unused note is no target (C2-A-025, C2-H-025, C2-I-084, C2-H-083).
 */
final class VisibleFootnoteHeadingsPortTest extends TestCase
{
    public function testHeadingIdsFollowFirstReferenceOrder(): void
    {
        $html = Carve::render("x[^b] y[^a]\n\n[^a]: # H\n\n[^b]: # H\n\n[H][]\n");

        self::assertStringContainsString('<p><a href="#H">H</a></p>', $html);
        self::assertMatchesRegularExpression('/<li id="fn1">\s*<h1 id="H">H<\/h1>/', $html);
        self::assertMatchesRegularExpression('/<li id="fn2">\s*<h1 id="H-2">H<\/h1>/', $html);
    }

    public function testAnUnusedNoteSuppliesNoHeadingTarget(): void
    {
        self::assertSame('<p>[H][]</p>', Carve::render("[H][]\n\n[^a]: {#x}\n  # H\n"));
    }
}
