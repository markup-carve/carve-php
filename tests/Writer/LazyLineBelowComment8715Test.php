<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-161: no effective plus form is left where the paragraph holds a braced comment over two lines (carve#8715).
 */
final class LazyLineBelowComment8715Test extends TestCase
{
    #[DataProvider('sources')]
    public function testWritesNoPlusForm(string $source, string $expected): void
    {
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([$expected, []], [$written->source, $written->diagnostics]);
        self::assertSame($expected, Carve::format($expected));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        $plus = "{*\n- (*\n\n  - +\nx\n";
        $item = "{*\n- (*\n\n  - x\n";

        yield 'comment over two lines' => ["[^a]: *a \\----> {% b\n  c %}\n" . $plus, "[^a]: *a \\----> {% b\n  c %}\n" . $item];
        yield 'comment on one line' => ["[^a]: *a \\----> {% b %}\n" . $plus, "[^a]: *a \\----> {% b %}\n" . $item];
        yield 'comment over three lines' => [
            "[^a]: *a \\----> {% b\n  c\n  d %}\n" . $plus,
            "[^a]: *a \\----> {% b\n  c\n  d %}\n" . $item,
        ];
    }
}
