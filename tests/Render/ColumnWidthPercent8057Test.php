<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\ColumnWidth;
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
            $this->assertSame($expected, (new ColumnWidth())->percent((float)$expected / 100));
        }
    }

    public function testAWidthKeepsTheDigitsThatTellItApart(): void
    {
        // carve-js 0.2.5 writes this one so too: no shorter decimal divided by 100 gives the width 0.007.
        $this->assertSame('0.7000000000000001', (new ColumnWidth())->percent(0.007));
        $this->assertSame('33.33333333333333', (new ColumnWidth())->percent(1 / 3));
        $this->assertSame('0.000000000001', (new ColumnWidth())->percent(1e-14));
        $this->assertSame('30.000000000001', (new ColumnWidth())->percent(0.30000000000001));
        // Not 50.00000000000003, which reads back too: carve-js 0.2.5 rounds the product, and the engines write the same.
        $this->assertSame('50.000000000000036', (new ColumnWidth())->percent(50.00000000000003 / 100));
    }

    /**
     * The 17th digit of the product is an exact 5, which toPrecision(16) of JavaScript rounds up.
     */
    public function testAPercentHalfwayBetweenTwoDecimalsRoundsUp(): void
    {
        $this->assertSame('50.00039672851563', (new ColumnWidth())->percent(0.50000396728515625));
        $this->assertSame('50.000152587890625', (new ColumnWidth())->percent(0.50000152587890625));
        $this->assertStringContainsString(
            '<col style="width: 50.00039672851563%;">',
            Carve::render("{widths=50.000396728515625}\n| a |\n"),
        );
    }

    public function testAWidthBelowTheNormalFloatsKeepsItsFewDigits(): void
    {
        $this->assertSame('0.' . str_repeat('0', 321) . '5', (new ColumnWidth())->percent(5e-324));
        $width = '0.' . str_repeat('0', 317) . '1';
        $this->assertStringContainsString('<col style="width: ' . $width . '%;">', Carve::render("{widths=$width}\n| a |\n"));
    }

    public function testTheIniSettingForFloatsChangesNoWidth(): void
    {
        $setting = (string)ini_get('serialize_precision');
        try {
            foreach (['17', '5'] as $precision) {
                ini_set('serialize_precision', $precision);
                $this->assertStringContainsString('<col style="width: 0.1%;">', Carve::render("{widths=0.1}\n| a |\n"));
                $this->assertSame('7', (new ColumnWidth())->percent(0.07));
                $this->assertSame('33.33333333333333', (new ColumnWidth())->percent(1 / 3));
                $this->assertSame('0.000000000001', (new ColumnWidth())->percent(1e-14));
            }
        } finally {
            ini_set('serialize_precision', $setting);
        }
    }
}
