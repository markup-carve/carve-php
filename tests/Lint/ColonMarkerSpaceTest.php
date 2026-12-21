<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ColonMarkerSpaceTest extends TestCase
{
    public function testInteriorBomCountsAsTextAfterTheColonRun(): void
    {
        $finding = Carve::lint(":::\u{FEFF}")[0];
        self::assertSame('block-marker-as-text', $finding->code->value);
        self::assertSame(6, $finding->range?->endOffset);
        self::assertSame([], Carve::lint("\u{FEFF}::: box\nx\n:::"));
    }
}
