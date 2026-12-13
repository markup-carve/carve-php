<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTableTypography6481Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tableCells(): iterable
    {
        yield 'two body cells' => ["| A | B |\n| --- | --- |\n| x | y |\n", "| A | B |\n| — | — |\n| x | y |\n"];
        yield 'first header and last body cell' => ["| --- | B |\n|---|---|\n| x | --- |\n", "|= — |= B |\n| x | — |\n"];
        yield 'last header cell' => ["| A | --- |\n|---|---|\n| x | y |\n", "|= A |= — |\n| x | y |\n"];
    }

    #[DataProvider('tableCells')]
    public function testDashRunInTableCell(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
