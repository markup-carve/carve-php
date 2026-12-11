<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\OptionErrorReason;
use PHPUnit\Framework\TestCase;

/**
 * A byte range a host builds by hand is refused with the engine's option error (carve#8042).
 */
final class ByteRangeErrorTest extends TestCase
{
    public function testAValidRangeIsKept(): void
    {
        $range = new ByteRange(2, 2);
        $this->assertSame([2, 2], [$range->startOffset, $range->endOffset]);
    }

    public function testANegativeStartIsAnOptionError(): void
    {
        $this->assertRefused('/range/startOffset', static fn () => new ByteRange(-1, 3));
    }

    public function testAnEndBeforeTheStartIsAnOptionError(): void
    {
        $this->assertRefused('/range/endOffset', static fn () => new ByteRange(4, 3));
    }

    private function assertRefused(string $path, Closure $build): void
    {
        try {
            $build();
            $this->fail('no CarveOptionError');
        } catch (CarveOptionError $e) {
            $this->assertSame(['range', $path, OptionErrorReason::InvalidValue], [$e->option, $e->path, $e->reason]);
        }
    }
}
