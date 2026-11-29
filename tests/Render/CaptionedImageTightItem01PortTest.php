<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CaptionedImageTightItem01PortTest extends TestCase
{
    public function testAContinuationMarkerAttachesOneBlockCaptionUnderImage(): void
    {
        // 0.1.18: Parser/AContinuationMarkerAttachesOneBlockTest::testACaptionUnderTheAttachedImageStaysWithIt.
        $this->assertSame(
            "<ul>\n  <li>x\n    <figure>\n      <img src=\"i.png\" alt=\"a\">\n"
                . "      <figcaption>cap</figcaption>\n    </figure>\n  </li>\n</ul>",
            Carve::render("- x\n\n  ![a](i.png)\n  ^ cap"),
        );
    }

    public function testAnAttributeLineIsTheInterruptionTheMarkerWasForAttributedFigure(): void
    {
        // 0.1.18: Renderer/AnAttributeLineIsTheInterruptionTheMarkerWasForTest::testDoesTheSameForAnAttributedFigure.
        $this->assertSame(
            "<ul>\n  <li>x\n    <figure class=\"c\">\n      <img src=\"i.png\" alt=\"a\">\n"
                . "      <figcaption>cap</figcaption>\n    </figure>\n  </li>\n</ul>",
            Carve::render("- x\n\n  {.c}\n  ![a](i.png)\n  ^ cap"),
        );
    }
}
