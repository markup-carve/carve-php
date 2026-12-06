<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmDirectiveNames6579Test extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function provider(): iterable
    {
        yield ['note{5=v a=b}', "{a=b}\n::: note\nx\n:::\n"];
        yield ['note{-x=v}', "::: note\nx\n:::\n"];
        yield ['5note{a=b}', "{a=b}\n::: 5note\nx\n:::\n"];
        yield ['note-', "\\:::note-\nx\n\\:::\n"];
        yield ['note{:a=b}', "\\:::note{:a=b}\nx\n\\:::\n"];
    }

    #[DataProvider('provider')]
    public function testName(string $opener, string $carve): void
    {
        $this->assertSame($carve, Carve::importDocument(":::{$opener}\nx\n:::\n", ...Opts::import(['from' => 'gfm']))->source);
    }
}
