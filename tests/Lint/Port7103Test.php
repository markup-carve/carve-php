<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Port7103Test extends TestCase
{
    /**
     * Port of carve-rs 0.1.14 tests/a_quote_fence_below_a_quote_lints.rs.
     *
     * @return array<string, array{string, list<int>}>
     */
    public static function cases(): array
    {
        return [
            'list item' => ["- > a\n  ::: >\n  b\n  :::\n", [8]],
            'ordered item' => ["1. > a\n   ::: >\n   b\n   :::\n", [10]],
            'quote mark is empty' => ["- > a\n  > \n  ::: >\n  b\n  :::\n", [13]],
            'nested quote fence' => ["- > a\n  > ::: >\n  > b\n  > :::\n", []],
            'separated blocks' => ["- > a\n\n  ::: >\n  b\n  :::\n", []],
            'top level quote' => ["> a\n::: >\nb\n:::\n", [4]],
        ];
    }

    /**
     * @param string $source
     * @param list<int> $expected
     */
    #[DataProvider('cases')]
    public function testFenceAfterMarkedQuote(string $source, array $expected): void
    {
        $starts = array_map(
            static fn ($d): int => $d->range?->startOffset,
            array_values(array_filter(
                Carve::lint($source),
                static fn ($d): bool => $d->code->value === 'quote-fence-ends-the-quote-above',
            )),
        );

        self::assertSame($expected, $starts);
    }
}
