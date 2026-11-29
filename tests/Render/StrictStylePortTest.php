<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 strict safe-mode attribute policy restored by carve-php#6239.
 */
final class StrictStylePortTest extends TestCase
{
    public function testStrictStylePolicyKeepsSafeDataAttributes(): void
    {
        // 0.1 test: Extension/TabsExtensionTest::testWrapperAttributesUseSafeModeFiltering.
        $source = "{style=\"color:red\" data-ok=\"1\"}\n:::\nContent.\n:::";
        $expected = "<div data-ok=\"1\">\n  <p>Content.</p>\n</div>";
        self::assertSame($expected, Carve::render($source, ['stripAuthoredStyle' => true]));
        self::assertSame($expected, Carve::writeTo('html', Carve::parse($source), ['stripAuthoredStyle' => true]));
        self::assertStringContainsString('style="color:red"', Carve::render($source));
    }
}
