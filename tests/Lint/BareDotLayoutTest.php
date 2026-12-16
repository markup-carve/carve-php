<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class BareDotLayoutTest extends TestCase
{
    public function testAutomaticItemsKeepTheirMarkerAndColumn(): void
    {
        foreach (['.', '1.'] as $first) {
            $source = "  $first a\n . b\n";
            $nodes = Carve::parseWithLayout($source)->layout->nodes;
            self::assertSame($first, $nodes[1]->markerRaw);
            self::assertSame(2, $nodes[1]->markerColumn);
            self::assertSame('.', $nodes[3]->markerRaw);
            self::assertSame(1, $nodes[3]->markerColumn);
            $findings = Carve::lint($source);
            self::assertCount(1, $findings);
            self::assertSame('uneven-list-indent', $findings[0]->code->value);
            self::assertSame('/children/0/children/1', $findings[0]->path);
        }
    }
}
