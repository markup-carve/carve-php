<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016: the CR at the end of a line is lost with the blanks before it, and the text keeps its other escapes.
 */
final class BlankBeforeFinalCrTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'braces in an item' => ["- {.a} [ ] \r", "- \\{.a} [ ] \r\n"],
            'braces' => ["{.a} x \r", "\\{.a} x \r\n"],
            'tab' => ["{.a} [ ]\t\r", "\\{.a} [ ]\t\r\n"],
            'star' => ["*a \r", "\\*a \r\n"],
            'no blank' => ["*a\r", "\\*a\r\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testKeepsTheEscape(string $source, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics($source);

        self::assertSame($expected, $formatted->source);
        self::assertSame(['field-unspellable'], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            $formatted->diagnostics,
        ));
    }
}
