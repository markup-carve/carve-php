<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DashGroupRepairTest extends TestCase
{
    public function testAnEarlierRunDoesNotHideTheEscapeBeforeAnArrow(): void
    {
        $source = 'x --------------\---- ----\--->' . "\n";
        self::assertSame($source, Carve::write(Carve::parse($source)));
        self::assertSame($source, Carve::format($source));
    }
}
