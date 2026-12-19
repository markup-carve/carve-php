<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class FenceMetadataTest extends TestCase
{
    public function testHeldBlankSeparatesTypedMetadata(): void
    {
        $input = "- ```\n\n---l";
        self::assertSame("<ul>\n  <li>\n    <pre><code></code></pre>\n  </li>\n</ul>", Carve::render($input));
        self::assertSame("- ```\n  ```\n\n---l\n---\n", Writer::format($input));
    }

    public function testTypedParagraphStaysOutsideClosedFences(): void
    {
        foreach (['```', '%%%'] as $mark) {
            $expected = "- $mark\n  $mark\n---l\n";
            self::assertSame($expected, Writer::format("- $mark\n---l"));
            self::assertSame($expected, Writer::format($expected));
        }
    }
}
