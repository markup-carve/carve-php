<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-045, C2-B-181: an unclosed quote of an included table is reported as on an authored fence, at the quote, in the
 * coordinates of the included file.
 */
final class UnclosedQuote8873Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int}> The file, the directive options and the offset of the quote.
     */
    public static function files(): array
    {
        return [
            'last line' => ["a,b\nc,\"d\n", '@code:csv', 6],
            'content below' => ["a,b\nc,\"d\ne,f\n", '@code:csv', 6],
            'first byte' => ["\"a,b\nc,d\n", '@code:csv', 0],
            'last byte' => ['a,"', '@code:csv', 2],
            'closed and escaped quotes above' => ["\"a\",\"b\"\"\"\nc\"d,\"e\"\"\n", '@code:csv', 14],
            'byte order mark' => ["\u{FEFF}a,b\nc,\"d\n", '@code:csv', 9],
            'non-ASCII text and CRLF' => ["é,b\r\nc,\"d\r\n", '@code:csv', 8],
            'tabs' => ["a\tb\nc\t\"d\n", '@code:tsv', 6],
            'region marker above' => ["a,b\n#region r\nc,\"d\n", '@code:csv', 16],
            'outside the selected record' => ["a,b\nc,d\ne,\"f\n", '@rows:2-2 @code:csv', 10],
            'selected column' => ["a,b\nc,\"d\n", '@cols:"a" @code:csv', 6],
        ];
    }

    #[DataProvider('files')]
    public function testTheRangeIsTheQuoteInTheFile(string $text, string $selection, int $quote): void
    {
        $source = "text\n\n{table}\n{{ t.csv $selection }}\n";
        $options = self::options($text);
        foreach ([Carve::parseWithDiagnostics($source, $options)->diagnostics, Carve::lint($source, $options)] as $entries) {
            [$entry] = self::malformed($entries);
            self::assertSame('t.csv', $entry->file);
            self::assertSame('/children/1/children/0', $entry->path);
            self::assertSame([$quote, $quote + 1], [$entry->range?->startOffset, $entry->range?->endOffset]);
        }
    }

    public function testTheRangeIsTheOneOfAnAuthoredFence(): void
    {
        $body = "a,b\nc,\"d\ne,f\n";
        $opener = "{table}\n```csv\n";
        [$authored] = self::malformed(Carve::parseWithDiagnostics("$opener$body```\n")->diagnostics);
        [$included] = self::malformed(Carve::parseWithDiagnostics("{table}\n{{ t.csv @code:csv }}\n", self::options($body))->diagnostics);

        self::assertNotNull($authored->range);
        self::assertSame($authored->range->startOffset - strlen($opener), $included->range?->startOffset);
        self::assertSame($authored->range->endOffset - strlen($opener), $included->range->endOffset);
        self::assertSame($authored->message, $included->message);
    }

    public function testClosedQuotesAreNotReported(): void
    {
        $options = self::options("\"a\",\"b\"\"\"\nc\"d,\"e\nf\"\n");
        $result = Carve::parseWithDiagnostics("{table}\n{{ t.csv @code:csv }}\n", $options);

        self::assertSame([], self::malformed($result->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function malformed(array $entries): array
    {
        return array_values(array_filter(
            $entries,
            static fn (Diagnostic $entry): bool => $entry->code->value === 'delimited-table-malformed',
        ));
    }

    private static function options(string $text): Options
    {
        return new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($text, $request->path),
        ));
    }
}
