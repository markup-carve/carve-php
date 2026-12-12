<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ComparisonSignsRulingTest extends TestCase
{
    public function testExactComparisonRuns(): void
    {
        $source = "a !== b, a >>= b, x <<= 1, f >=> g, f <=< g, x =>= y, a !=! b\n"
            . "a != b, a!=b, 0<=x<=1, x >= y, a<=b\n";

        self::assertSame(
            "<p>a !== b, a &gt;&gt;= b, x &lt;&lt;= 1, f &gt;=&gt; g, f &lt;=&lt; g, x =&gt;= y, a !=! b\n"
            . 'a ≠ b, a≠b, 0≤x≤1, x ≥ y, a≤b</p>',
            Carve::render($source),
        );
    }

    public function testLongerOperatorsWriteBackAsText(): void
    {
        foreach (['!==', '>>=', '<<=', '>=>', '<=<', '=>=', '!=!'] as $run) {
            $source = 'a ' . $run . ' b';
            $written = $run === '=>=' ? 'a \=>= b' : $source;
            self::assertSame($written . "\n", Carve::write(Carve::parse($source)), $run);
        }
    }

    public function testEscapedNeighborsKeepTheirNodes(): void
    {
        foreach (['!=\=', '<=\<', '==>\<=', '-->\!='] as $source) {
            self::assertSame($source . "\n", Carve::format($source), $source);
        }
    }
}
