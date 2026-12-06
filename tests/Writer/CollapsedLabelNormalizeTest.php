<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class CollapsedLabelNormalizeTest extends TestCase
{
    public function testNestedPairInCollapsedLabelKeepsTheKeySpelling(): void
    {
        $source = "*[[*]*[]][]*\n";
        $expected = "{*[[*]*[]][]*}\n";

        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($source, Opts::of(['normalize' => true])));
    }
}
