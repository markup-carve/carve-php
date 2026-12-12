<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Generated6585Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function examples(): iterable
    {
        yield 'punctuated raw format' => ['djot', "`x`{=1.0}\n", "[x]{}\n"];
        yield 'slash raw format' => ['djot', "`x`{=a/b}\n", "[x]{}\n"];
        yield 'underscore remains literal' => ['djot', "`x`{=a_b}\n", "`x`{=a_b}\n"];
        yield 'term attribute group' => ['djot', ": {_x=v}\n  y\n", ":: y\n: %%\n"];
        yield 'term invalid group remains text' => ['djot', ": {bad}\n  y\n", ":: {bad}\n   y\n: %%\n"];
    }

    #[DataProvider('examples')]
    public function testImport(string $from, string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from]))->source);
    }

    public function testFootnoteLabelLimit(): void
    {
        $short = str_repeat('L', 999);
        $long = $short . 'L';
        $source = "x[^{$long}]\n\n[^{$long}]: n\n";
        self::assertSame("x\\[^{$long}]\n\n\\[^{$long}]: n\n", Carve::importDocument(
            $source,
            ...Opts::import(['from' => 'gfm']),
        )->source);
        self::assertSame("x[^{$short}]\n\n[^{$short}]: n\n", Carve::importDocument(
            "x[^{$short}]\n\n[^{$short}]: n\n",
            ...Opts::import(['from' => 'gfm']),
        )->source);
    }
}
