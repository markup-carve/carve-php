<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-020 (CC-8696): a finding inside a selected part of an included file counts in the coordinates of the file.
 */
final class SelectionFindings7730Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int, int}>
     */
    public static function selections(): array
    {
        return [
            'lines' => ["intro line\n:::note!\n:::\n", '@lines:2-3', 18, 19],
            'claimed div' => ["intro line\n:::details!\n:::\n", '@lines:2-3', 21, 22],
            'non-ASCII lines above' => ["é\n\n:::note!\n:::\n", '@lines:3-4', 11, 12],
            'region' => ["a\n%% #region r\n:::note!\n:::\n%% #endregion r\n", '@region:r', 22, 23],
            'byte order mark' => ["\u{FEFF}intro line\n:::note!\n:::\n", '@lines:2-3', 21, 22],
        ];
    }

    #[DataProvider('selections')]
    public function testTheRangeCountsInTheFile(string $text, string $selection, int $start, int $end): void
    {
        [$entry] = self::report($text, $selection);

        self::assertSame('fence-title-syntax', $entry['code']);
        self::assertSame('a.crv', $entry['file'] ?? null);
        self::assertSame(['startOffset' => $start, 'endOffset' => $end], $entry['range'] ?? null);
    }

    #[TestWith(["intro\n> ```\n> y\n\nx\n", '@lines:2-5', 'it ends at the end of its container on line 3'])]
    #[TestWith(["intro\n- a\n\n ```\n b\n+\nx\n", '@lines:2-7', 'a continuation marker on line 6 ends it'])]
    #[TestWith(["```\ny\n", '@lines:1-2', 'it runs to the end of the document'])]
    public function testTheMessageNamesTheLineOfTheFile(string $text, string $selection, string $ending): void
    {
        self::assertStringContainsString($ending, self::report($text, $selection)[0]['message'] ?? '');
    }

    /**
     * @return array<array{code: string, message?: string, file?: string, range?: array{startOffset: int, endOffset: int}}>
     */
    private static function report(string $text, string $selection): array
    {
        $options = new Options(
            extensions: Opts::standard('carve.details'),
            includes: new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($text, 'a.crv')),
        );
        $entries = json_decode(json_encode(
            Carve::parseWithDiagnostics('{{ a.crv ' . $selection . " }}\n", $options)->diagnostics,
            JSON_THROW_ON_ERROR,
        ), true, 512, JSON_THROW_ON_ERROR);

        return is_array($entries) ? $entries : [];
    }
}
