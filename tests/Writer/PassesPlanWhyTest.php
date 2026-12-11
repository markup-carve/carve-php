<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Check\PlanWhy;
use PHPUnit\Framework\TestCase;

/**
 * The plan reason of the passes costs a whole plan write of the tree, so it is written on first read only (#7249).
 */
final class PassesPlanWhyTest extends TestCase
{
    public function testReasonIsWrittenOnFirstReadOnly(): void
    {
        $calls = 0;
        $why = new PlanWhy(function () use (&$calls): ?string {
            $calls++;

            return 'depth cap';
        });
        $this->assertSame(0, $calls);
        $this->assertSame('depth cap', $why->reason());
        $this->assertSame('depth cap', $why->reason());
        $this->assertSame(1, $calls);
    }

    public function testNullReasonIsKept(): void
    {
        $calls = 0;
        $why = new PlanWhy(function () use (&$calls): ?string {
            $calls++;

            return null;
        });
        $this->assertNull($why->reason());
        $this->assertNull($why->reason());
        $this->assertSame(1, $calls);
    }
}
