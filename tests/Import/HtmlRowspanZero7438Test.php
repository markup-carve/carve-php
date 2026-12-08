<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlRowspanZero7438Test extends TestCase
{
    public function testImpliedBodySpansRemainingRows(): void
    {
        $html = '<table><tr><th>A</th><th>B</th></tr><tr><td rowspan="0">x</td><td>1</td></tr>'
            . '<tr><td>2</td></tr></table>';
        $result = Carve::importDocument($html);

        self::assertSame("|= A |= B |\n| x | 1 |\n| ^ | 2 |\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testLastRowHasNoSpanOrRepair(): void
    {
        $result = Carve::importDocument('<table><tr><td>A</td></tr><tr><td rowspan="0">x</td></tr></table>');

        self::assertSame("| A |\n| x |\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testExplicitHeadEndsBeforeBody(): void
    {
        $html = '<table><thead><tr><th rowspan="0">A</th><th>B</th></tr><tr><th>C</th></tr></thead>'
            . '<tbody><tr><td>1</td><td>2</td></tr></tbody></table>';
        $result = Carve::importDocument($html);

        self::assertSame("|= A |= B |\n|= ^ |= C |\n| 1 | 2 |\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testPromotedHeadClampsToTwoRows(): void
    {
        $html = '<table><tr><th rowspan="0">A</th><th>B</th></tr><tr><th>C</th></tr>'
            . '<tr><td>1</td><td>2</td></tr></table>';
        $result = Carve::importDocument($html);

        self::assertSame("|= A |= B |\n|= ^ |= C |\n| 1 | 2 |\n", $result->source);
        self::assertSame(['import-structure-repaired'], $result->codes());
    }

    public function testPromotedHeadClampsToOneRow(): void
    {
        $html = '<table><tbody><tr><th rowspan="0">A</th><th>B</th></tr>'
            . '<tr><td>1</td><td>2</td></tr></tbody></table>';
        $result = Carve::importDocument($html);

        self::assertSame("|= A |= B |\n| 1 | 2 |\n", $result->source);
        self::assertSame(['import-structure-repaired'], $result->codes());
    }
}
