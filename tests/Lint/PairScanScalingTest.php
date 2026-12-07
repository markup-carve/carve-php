<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Lint\NodeRulesA;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class PairScanScalingTest extends TestCase
{
    public function testInvalidOpenersDoNotSearchLaterClosers(): void
    {
        $small = str_repeat('x_a_ ', 500);
        $large = str_repeat('x_a_ ', 2000);
        self::assertSame([], NodeRulesA::pairRanges($small, '_', 'djot-emphasis-underscore'));
        self::assertSame([], NodeRulesA::pairRanges($large, '_', 'djot-emphasis-underscore'));
        $options = ['rules' => ['djot-emphasis-underscore' => 'on']];
        self::assertSame([], Carve::lint($large . "\n", Opts::of($options)));

        $smallWork = 0;
        $largeWork = 0;
        NodeRulesA::pairRanges($small, '_', 'djot-emphasis-underscore', $smallWork);
        NodeRulesA::pairRanges($large, '_', 'djot-emphasis-underscore', $largeWork);
        self::assertGreaterThan(0, $smallWork);
        self::assertLessThanOrEqual($smallWork * 4, $largeWork);
    }
}
