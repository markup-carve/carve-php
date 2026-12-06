<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotNoteInSpan6577Test extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function provider(): iterable
    {
        yield ["E=mc^2[^1]\n\n[^1]: n\n", "E=mc^2[^1]\n\n[^1]: n\n"];
        yield ["x^2 and y[^1] z\n\n[^1]: n\n", "x^2 and y[^1] z\n\n[^1]: n\n"];
        yield ["_a [^x_y] b_\n\n[^x_y]: n\n", "/a [^x_y] b/\n\n[^x_y]: n\n"];
        yield ["H~2~O x~y [^a~b]\n\n[^a~b]: n\n", "H{,2,}O x~y [^a~b]\n\n[^a~b]: n\n"];
        yield ["a^b^[^1]\n\n[^1]: n\n", "a{^b^}[^1]\n\n[^1]: n\n"];
    }

    #[DataProvider('provider')]
    public function testDelimiterInALabelClosesNoSpan(string $djot, string $carve): void
    {
        $this->assertSame($carve, Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
    }
}
