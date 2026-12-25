<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ImageCaptionScanTest extends TestCase
{
    public function testCaptionRequiresOneImage(): void
    {
        $this->assertSame(
            "<p>![:a[^x<a href=\"u\">[ aa ]</a>\n^ Caption</p>",
            Carve::render("![:a[^x[[ aa ]](u)\n^ Caption\n"),
        );
        foreach (['![{k="]"} b](u)', '![:a[^]](u)', '![{# [^ aa #}](u)'] as $image) {
            $this->assertStringContainsString('<figcaption>Caption</figcaption>', Carve::render($image . "\n^ Caption\n"));
        }
        foreach (['![[{k="]"}](u)', '![:a[b][c[ aa ]](u)', '![^[^[[^ aa]](u)'] as $line) {
            $this->assertStringContainsString('^ Caption</p>', Carve::render($line . "\n^ Caption\n"));
        }
    }
}
