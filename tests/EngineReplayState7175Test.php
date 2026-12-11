<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\EngineReplay;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Include\IncludeReplay;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class EngineReplayState7175Test extends TestCase
{
    public function testReplayClassesKeepNoPendingStaticState(): void
    {
        self::assertSame([], (new ReflectionClass(ClaimReplay::class))->getStaticProperties());
        self::assertSame([], (new ReflectionClass(IncludeReplay::class))->getStaticProperties());
    }

    public function testEachEngineCallConsumesOnlyItsOwnClaimReplay(): void
    {
        $outerClaims = new ClaimReplay([]);
        $innerClaims = new ClaimReplay([]);
        $outer = new EngineReplay($outerClaims);
        $inner = new EngineReplay($innerClaims);

        self::assertSame($innerClaims, $inner->takeClaims());
        self::assertNull($inner->takeClaims());
        self::assertSame($outerClaims, $outer->takeClaims());
        self::assertNull($outer->takeClaims());
    }
}
