<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MarkerNeighborsTest extends TestCase
{
    public function testVerticalWhitespaceDoesNotSeparateAColonMarker(): void
    {
        foreach (["\v", "\r", "\f"] as $character) {
            $input = ":::{$character}text";
            self::assertSame('block-marker-as-text', Carve::lint($input)[0]->code->value);
            self::assertSame("\\{$input}\n", Carve::format($input));
        }
    }

    public function testVariationSelectorReadsOnlyOneCodePoint(): void
    {
        foreach (["\u{FE0F}", "\u{E0100}", "\u{200D}"] as $join) {
            $input = "_{$join}\u{2028}_";
            self::assertSame([], Carve::lint($input, Opts::of(['upgrade' => true])));
            self::assertSame($input . "\n", Carve::format($input));
        }
    }
}
