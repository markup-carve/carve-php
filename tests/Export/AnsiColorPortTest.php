<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

/**
 * The colorless ANSI route restored by carve-php#6238.
 */
final class AnsiColorPortTest extends TestCase
{
    public function testAnsiCanKeepLayoutWithoutColor(): void
    {
        // 0.1 tests: NonHtmlCrossRefTest::testHeadingRefResolves and ::testForwardHeadingRefResolves (ansi row).
        $tree = Carve::parse("= Title\n\nSee </#Title>.");
        $expected = "Title\n═════\n\nSee Title.\n";
        self::assertSame($expected, (new AnsiExporter())->export($tree, ['colors' => false])->output);
        self::assertSame($expected, Carve::writeTo('ansi', $tree, ['colors' => false]));
        self::assertStringContainsString("\e[", Carve::writeTo('ansi', $tree));
    }

    public function testAnsiColorOptionRequiresBoolean(): void
    {
        $this->expectException(OptionError::class);
        (new AnsiExporter())->export(Carve::parse('text'), ['colors' => 'off']);
    }
}
