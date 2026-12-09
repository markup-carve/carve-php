<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6906: the legacy repair planner reads the siblings of a typed tree, whose children are `Node` objects.
 */
final class LegacyRepairTypedSiblingsTest extends TestCase
{
    public function testEarlyNoteClosersReadTheTypedSiblingsWithoutWarnings(): void
    {
        // CC-2165: the reported note openers sit in a strong's children.
        $source = '^[/\\`[`[/[^]]][<]';
        $expected = "^\\[\\/\\`[\\`\\[\\/\\[^\\]\\]][<]\n";
        $this->assertSame($expected, Carve::format($source));
        $this->assertSame($expected, self::legacy($source));
    }

    private static function legacy(string $source): string
    {
        $previous = getenv('CARVE_LEGACY_REPAIR');
        putenv('CARVE_LEGACY_REPAIR=1');
        $warnings = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = $message . ' at ' . $file . ':' . $line;

            return true;
        });
        try {
            $written = Carve::format($source);
        } finally {
            restore_error_handler();
            $previous === false ? putenv('CARVE_LEGACY_REPAIR') : putenv('CARVE_LEGACY_REPAIR=' . $previous);
        }
        self::assertSame([], $warnings);

        return $written;
    }
}
