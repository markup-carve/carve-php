<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-003: the columns inside a quote count from behind its innermost mark, also where that mark stands behind the
 * marker of the item, description or footnote that holds the quote.
 */
final class QuoteOnMarkerLine8986Test extends TestCase
{
    /**
     * @var string
     */
    private const UNEVEN = 'uneven-list-indent';

    /**
     * @return array<string, array{string, list<array{int|null, int|null}>}> The source and the marker and content column
     *   of each entry inside the quotes.
     */
    public static function aligned(): array
    {
        return [
            'bullets' => ["- > - a\n  > - b\n", [[0, 2], [0, 2]]],
            'numbers' => ["- > 1. a\n  > 2. b\n", [[0, 3], [0, 3]]],
            'in a numbered item' => ["1. > - a\n   > - b\n", [[0, 2], [0, 2]]],
            'in a bare dot item' => [". > - a\n  > - b\n", [[0, 2], [0, 2]]],
            'two quotes' => ["- > > - a\n  > > - b\n", [[0, 2], [0, 2]]],
            'an item inside a quote' => ["> - > - a\n>   > - b\n", [[0, 2], [0, 2], [0, 2]]],
            'a quote in an item in a quote' => ["- > - > - a\n  >   > - b\n", [[0, 2], [0, 2], [0, 2]]],
            'an item with attributes' => ["-{.x} > - a\n      > - b\n", [[0, 2], [0, 2]]],
            'a brace and a quote mark in an attribute value' => [
                '-{title="} > "} > - a' . "\n" . str_repeat(' ', 16) . "> - b\n",
                [[0, 2], [0, 2]],
            ],
            'a task item' => ["- [>] > - a\n  > - b\n", [[0, 2], [0, 2]]],
            'a tab behind the marker' => ["- \t> - a\n\t> - b\n", [[0, 2], [0, 2]]],
            'a description' => [":: t\n: > - a\n  > - b\n", [[0, 2], [0, 2]]],
            'a footnote' => ["[^é]: > - a\n      > - b\n\nx[^é]\n", [[0, 2], [0, 2]]],
            'indented alike' => ["- >  - a\n  >  - b\n", [[1, 3], [1, 3]]],
            'headings' => ["- > # a\n  > # b\n", [[0, null], [0, null]]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{int|null, int|null}> $columns
     */
    #[DataProvider('aligned')]
    public function testTheColumnsCountFromTheQuoteMark(string $source, array $columns): void
    {
        self::assertNotContains(self::UNEVEN, self::codes($source));
        self::assertSame($columns, self::columnsInQuotes($source));
    }

    public function testAnUnevenListInTheQuoteIsStillReported(): void
    {
        $source = "- >  - a\n  > - b\n";
        self::assertContains(self::UNEVEN, self::codes($source));
        self::assertSame([[1, 3], [0, 2]], self::columnsInQuotes($source));
    }

    public function testTheContinuationStyleComparesColumnsOfOneOrigin(): void
    {
        $styles = array_column(self::entries("- > - a\n  >   b\n"), 'continuationStyle', 'path');
        self::assertSame('indent', $styles['/children/0/children/0/children/0/children/0/children/0'] ?? null);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function fences(): array
    {
        return [
            'behind a paragraph' => ["- > a\n  ::: >\n  b\n  :::\n", 1],
            'behind bullets' => ["- > - a\n  ::: >\n  b\n  :::\n", 1],
            'behind numbers' => ["- > 1. a\n  ::: >\n  b\n  :::\n", 1],
            'outside the item' => ["- > - a\n::: >\nb\n:::\n", 0],
        ];
    }

    #[DataProvider('fences')]
    public function testTheOwnerOfAQuoteIsTheItemAroundIt(string $source, int $reports): void
    {
        self::assertCount($reports, array_keys(self::codes($source), 'quote-fence-ends-the-quote-above', true));
    }

    /**
     * @return list<string>
     */
    private static function codes(string $source): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code->value, Carve::lint($source));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function entries(string $source): array
    {
        return Carve::parseWithLayout($source)->layout->jsonSerialize()['nodes'];
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private static function columnsInQuotes(string $source): array
    {
        $columns = [];
        foreach (self::entries($source) as $entry) {
            if (isset($entry['markerColumn']) && strrpos(substr($source, 0, $entry['startOffset']), '> ') !== false) {
                $columns[] = [$entry['markerColumn'], $entry['contentColumn'] ?? null];
            }
        }

        return $columns;
    }
}
