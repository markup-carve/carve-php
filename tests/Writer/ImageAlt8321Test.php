<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ImageAlt8321Test extends TestCase
{
    public function testAltInterruptersRoundTrip(): void
    {
        foreach (
            [
                "> `c\n> | d`![a\n> \\| q |\n> b](u)\n",
                "![a\n\\***\nb](u)\n",
                "- ![a\n  \\****\n  \\| x | y |\n  | q |](u)\n",
                "![a\n**\n| q\n***](u)\n",
            ] as $source
        ) {
            self::assertSame($source, Carve::write(Carve::parse($source)));
            self::assertSame($source, Carve::format($source));
        }
    }
}
