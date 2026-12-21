<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class GlobNeighborTest extends TestCase
{
    public function testInteriorBomIsNotAGlobSeparator(): void
    {
        self::assertSame([], Carve::lint("*.\u{FEFF}*.a"));
        self::assertSame('glob-shaped-strong', Carve::lint('*.,*.a')[0]->code->value);
    }
}
