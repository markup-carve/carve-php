<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\Decimal;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-152: a column width is written times 100 as a decimal number, without the rounding error of the product.
 */
final class ColumnWidthPercent8057Test extends TestCase
{
    public function testEveryWholePercentIsWrittenAsAuthored(): void
    {
        for ($percent = 1; $percent <= 100; $percent++) {
            $html = Carve::render("{widths=$percent}\n| a |\n");
            $this->assertStringContainsString('<col style="width: ' . $percent . '%;">', $html);
        }
    }

    public function testTheEngineRendererWritesTheSame(): void
    {
        $html = Engine::toHtml("{widths=\"7,29,58\"}\n| a | b | c |\n");

        $this->assertStringContainsString('<col style="width: 7%;">', $html);
        $this->assertStringContainsString('<col style="width: 29%;">', $html);
        $this->assertStringContainsString('<col style="width: 58%;">', $html);
    }

    public function testEveryTenthOfAPercentIsWrittenAsAuthored(): void
    {
        for ($i = 1; $i <= 1000; $i++) {
            $expected = intdiv($i, 10) . ($i % 10 === 0 ? '' : '.' . $i % 10);
            $this->assertSame($expected, Decimal::percent((float)$expected / 100));
        }
    }

    public function testAWidthKeepsTheDigitsThatTellItApart(): void
    {
        // carve-js 0.2.5 writes this one so too: no shorter decimal divided by 100 gives the width 0.007.
        $this->assertSame('0.7000000000000001', Decimal::percent(0.007));
        $this->assertSame('33.33333333333333', Decimal::percent(1 / 3));
        $this->assertSame('0.000000000001', Decimal::percent(1e-14));
        $this->assertSame('30.000000000001', Decimal::percent(0.30000000000001));
    }
}
