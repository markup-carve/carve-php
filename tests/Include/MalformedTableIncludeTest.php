<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-045, C2-N-063: an unclosed quote in a table include is reported at the quote, counted in the included file.
 */
final class MalformedTableIncludeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int}> The include, the file and the offset of the quote.
     */
    public static function files(): array
    {
        return [
            'last record' => ['f @code:csv', "a,b\nc,d\"e\nf,\"g\n", 12],
            'first field' => ['f @code:csv', "\"a,b\n", 0],
            'after closed and doubled quotes' => ['f @code:csv', "a,\"b\"\n\"c\"\"\nd\",\"e\n", 14],
            'byte-order mark' => ['f @code:csv', "\u{FEFF}a,\"b\n", 5],
            'tab' => ['f @code:tsv', "a,\"b\t\"c\n", 5],
            'behind region markers' => ['f @code:csv', "#region r\na\n#endregion r\nb,\"c\n", 27],
            'outside the selected lines' => ['f @code:csv @lines:1-1', "a,b\nc,\"d\n", 6],
        ];
    }

    #[DataProvider('files')]
    public function testTheQuoteIsReportedInItsFile(string $include, string $text, int $offset): void
    {
        $source = "{table}\n{{ $include }}\n";
        $options = ['includes' => static fn (): array => ['text' => $text, 'id' => 'f']];
        $places = static fn (array $diagnostics): array => array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->file, $d->range?->startOffset, $d->range?->endOffset],
            $diagnostics,
        );
        $expected = [['delimited-table-malformed', 'f', $offset, $offset + 1]];

        self::assertSame($expected, $places(Carve::renderWithDiagnostics($source, ...Opts::render($options))->diagnostics));
        self::assertSame($expected, $places(Engine::renderWithDiagnostics($source, $options)->diagnostics));
    }
}
