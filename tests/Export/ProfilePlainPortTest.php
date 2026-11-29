<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\PlainTextExporter;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 profile effect restored by carve#7064.
 */
final class ProfilePlainPortTest extends TestCase
{
    public function testMinimalProfileDegradesImagesInPlainExport(): void
    {
        // 0.1 test: carve-rs 0.1.14 tests/profiles.rs::applies_to_non_html_renderers_too.
        $tree = Carve::parse('![a](x.png)');
        $exporter = new PlainTextExporter();
        self::assertSame("[img: a]\n", $exporter->export($tree, ['profile' => 'minimal'])->output);
        self::assertSame(['profile-construct-degraded'], $exporter->export($tree, ['profile' => 'minimal'])->codes());
        self::assertSame("a\n", Carve::writeTo('plain', $tree, ['profile' => 'full']));
    }
}
