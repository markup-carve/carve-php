<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\TestCase;

final class DashGroupRepairTest extends TestCase
{
    public function testAnEarlierRunDoesNotHideTheEscapeBeforeAnArrow(): void
    {
        $source = 'x --------------\---- ----\--->' . "\n";
        self::assertSame($source, Carve::write(Carve::parse($source)));
        self::assertSame($source, Carve::format($source));
    }

    public function testStructuralRecoveryStillSeesLaterPunctuation(): void
    {
        $arrow = 'x --------------\---- -\--->' . "\n";
        WrittenAs::assert($arrow, Carve::write(Carve::parse($arrow)));
        $input = 'x --------\---- !--------\- !----\->' . "\n";
        $expected = 'x --------\---- \!--------\- !----\->' . "\n";
        WrittenAs::assert($expected, Carve::write(Carve::parse($input)));
    }

    public function testStalledRepairReachesTheLastRun(): void
    {
        $line = 'x --------------\------- --------\---- !----\->';
        foreach ([$line, '/' . $line . '/ q'] as $input) {
            $source = $input . "\n";
            WrittenAs::assert($source, Carve::write(Carve::parse($source)));
            self::assertSame($source, Carve::format($source));
        }
    }

    public function testStructuralLossKeepsBothOpenerEscapes(): void
    {
        $input = 'x --------\---- !--------------\- !----\->' . "\n";
        $expected = 'x --------\---- \!--------------\- !----\->' . "\n";
        WrittenAs::assert($expected, Carve::write(Carve::parse($input)));
    }
}
