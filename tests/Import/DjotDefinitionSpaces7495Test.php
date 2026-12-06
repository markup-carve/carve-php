<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-js import/test/djot-definition-spaces-7495.test.ts.
 */
final class DjotDefinitionSpaces7495Test extends TestCase
{
    /**
     * @var array
     */
    private const TRAILING = ['', ' ', '  ', "\t", " \t", "\t ", '         '];

    private static function source(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function definitions(): iterable
    {
        foreach (self::TRAILING as $first) {
            foreach (["\n", "\r\n", ''] as $end) {
                yield 'one line, ' . json_encode([$first, $end]) => ["[x][r]\n\n[r]: /u{$first}{$end}", "[x](/u)\n"];
            }
            foreach (self::TRAILING as $last) {
                $name = json_encode([$first, $last]);

                yield "split, {$name}" => ["[x][r]\n\n[r]: /u{$first}\n  /v{$last}\n", "[x](/u/v)\n"];
                yield "split after the colon, {$name}" => [
                    "[x][r]\n\n[r]:{$first}\n  /u{$last}\n  /v{$first}\n",
                    "[x](/u/v)\n",
                ];
            }
        }

        yield 'split with CRLF' => ["[x][r]\r\n\r\n[r]: /u \r\n  /v \r\n", "[x](/u/v)\n"];
        yield 'in a quote' => ["[x][r]\n\n> [r]: /u \n>  /v \n", "[x](/u/v)\n\n>\n"];
        yield 'on an item marker line' => ["[x][r]\n\n- [r]: /u \n  t\n", "[x](/u)\n\n- t\n"];
        yield 'on a description marker line' => ["[x][r]\n\n: [r]: /u \n    /v\t\n\n  d\n", "[x](/u/v)\n\n:: d\n: %%\n"];
        yield 'before another definition' => ["[x][r] [y][s]\n\n[r]: /u \n[s]: /w\t\n\npara\n", "[x](/u) [y](/w)\n\npara\n"];
        yield 'before a paragraph' => ["[x][r]\n\n[r]: /u \npara\n", "[x](/u)\n\npara\n"];
        yield 'a footnote definition' => ["a[^n]\n\n[^n]: /u \n", "a[^n]\n\n[^n]: /u\n"];
    }

    #[DataProvider('definitions')]
    public function testSpacesAfterADestinationAreDropped(string $input, string $expected): void
    {
        self::assertSame($expected, self::source($input));
    }

    public function testALineWithATitleStaysText(): void
    {
        foreach (self::TRAILING as $after) {
            self::assertSame(self::source("[r]: /u \"t\"\n"), self::source("[r]: /u \"t\"{$after}\n"));
        }
    }
}
