<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8736: a row span that a shorter row cuts leaves an empty cell below it, not a cell with the text `^`.
 */
final class HtmlCutRowSpan8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function tables(): iterable
    {
        $loss = ['field-unspellable'];

        yield 'the last row' => ['<td rowspan=3>c<tr><td>d<tr><td>e<td>f', "| c |\n| d |\n| e | f | |\n", $loss];

        yield 'two rows' => [
            '<td rowspan=4>c<tr><td>d<tr><td>e<td>f<tr><td>g<td>h',
            "| c |\n| d |\n| e | f | |\n| g | h | |\n",
            $loss,
        ];

        yield 'a cell behind it' => ['<td rowspan=3>c<td>z<tr><td>d<tr><td>e<td>f<td>y', "| c | z |\n| d |\n| e | f | | y |\n", $loss];

        yield 'rows that reach it' => ['<td rowspan=3>c<tr><td>d<td>q<tr><td>e<td>f', "| c |\n| d | q | ^ |\n| e | f | ^ |\n", []];
    }

    /**
     * @param string $rows
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('tables')]
    public function testSource(string $rows, string $source, array $codes): void
    {
        $result = Carve::importDocument('<table><tr><td>a<td>b' . $rows . '</table>', ...Opts::import(['from' => 'html']));

        self::assertSame('| a | b ' . $source, $result->source);
        self::assertSame($codes, array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics));
        self::assertSame($result->source, Carve::format($result->source));
    }
}
