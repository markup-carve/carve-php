<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\Hub\DjotBlockParser;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tab after the marker opens a heading as a space does. The outputs are those of carve-js.
 */
final class DjotTabHeading7806Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function inputs(): array
    {
        return [
            'empty heading' => ["#\t\n", "\n", ['structure-unspellable']],
            'heading with text' => ["#\ta\n", "= a\n", []],
            'continuation of the same level' => ["# a\n#\tb\n", "= a\n  b\n", []],
            'heading of another level' => ["# a\n##\tb\n", "= a\n\n== b\n", []],
            'in an item' => ["- #\tb\nc\n", "- = b\n    c\n", []],
            'empty in an item' => ["- #\t\n", "- %%\n", ['import-structure-repaired']],
            'in a quote' => ["> #\tb\n", "> = b\n", []],
            'no heading inside a paragraph' => ["a\n#\tb\n", "a\n#\tb\n", []],
        ];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('inputs')]
    public function testReadsATabAfterTheHeadingMarker(string $input, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $this->assertSame($codes, array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function headings(): array
    {
        return [
            'space' => ["# a\n\n"],
            'tab' => ["#\ta\n\n"],
            'levels in turn' => ["#\ta\n##\tb\n"],
            'indented continuation' => ["# a\n     # b\n\n"],
        ];
    }

    #[DataProvider('headings')]
    public function testManyHeadingsAreLinear(string $heading): void
    {
        $parse = static fn (int $count) => static fn () => (new DjotBlockParser())->parse(str_repeat($heading, $count));

        self::assertLessThan(Linearity::LIMIT, Linearity::excess($parse(1000), $parse(8000), 8));
    }
}
