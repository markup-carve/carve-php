<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MalformedNeighborTest extends TestCase
{
    public function testMalformedPrefixDoesNotHideTheGlobSeparator(): void
    {
        $entries = Carve::lint("*.a\xFFz,*.h");
        self::assertSame('glob-shaped-strong', $entries[0]->code->value);
    }

    public function testOnlyTheImmediateNeighborDecidesTheOpener(): void
    {
        $entries = Carve::lint("p\xFF a_x _ok_", Opts::of(['upgrade' => true]));
        self::assertSame('deprecated-bare-underline', $entries[0]->code->value);
        self::assertSame(7, $entries[0]->range?->startOffset);
    }
}
