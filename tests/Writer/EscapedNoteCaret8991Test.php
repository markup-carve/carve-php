<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089, C2-W-166 (carve#8991): a text `^[` and the caret pairs behind it take no backslash where the text reads back
 * bare, also where the first repair escaped the caret of that opener.
 */
final class EscapedNoteCaret8991Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forms(): iterable
    {
        yield 'reported by the fuzz' => ['^[\\^[]()[^[]]()', '^[^[]()[^[]]()'];
        yield 'every caret escaped' => ['\\^[\\^[]()[\\^[]]()', '^[^[]()[^[]]()'];
        yield 'spans in an item' => ['- a ^[\\^[]{.a}b[^[]]{.b}', '- a ^[^[]{.a}b[^[]]{.b}'];
        yield 'one paragraph of two' => [
            "^[\\^[]()[^[]]()\n\n^[\\^[]()",
            "^[^[]()[^[]]()\n\n\\^[\\^[]()",
        ];

        yield 'before another opener' => ['^[\\^[]()[^[]]() ^[', '^[^[]()[^[]]() ^['];

        yield 'behind an earlier note opener' => ['^[[^x]()[^[]]()^[\\^[[^]()]', '^[[^x]()[^[]]()^[^[[^]()]'];

        // `^[^[]()` holds a footnote.
        yield 'opener that needs it' => ['^[\\^[]()', '\\^[\\^[]()'];
        yield 'link behind an escaped caret' => ['\\^[\\^a](u) [^b]', '\\^[\\^a](u) [^b]'];
    }

    #[DataProvider('forms')]
    public function testKeepsNoBackslashInTextThatReadsBackBare(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source . "\n");

        self::assertSame([$expected . "\n", []], [$result->source, $result->diagnostics]);
        self::assertSame($expected . "\n", Carve::format($expected . "\n"));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }
}
