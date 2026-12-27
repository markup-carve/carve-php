<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-035, C2-I-039: many attribute blocks glued to one inline element.
 */
final class AttributeRunTest extends TestCase
{
    #[TestWith(['`x`'])]
    #[TestWith(['*x*'])]
    public function testManyDistinctKeysAreLinear(string $host): void
    {
        $small = self::blocks($host, 500);
        $large = self::blocks($host, 4000);
        $excess = Linearity::excess(static fn () => Carve::render($small), static fn () => Carve::render($large), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testVariantsOfAKeyMergeBehindTheRun(): void
    {
        $this->assertSame(
            '<p><code id="i" class="c d" abbr="3" k="2">x</code> <strong Time="3">b</strong> <abbr title="1" ABBR="2">s</abbr></p>',
            trim(Carve::render('`x`{abbr=1 .c}{ABBR=2}{#i .d}{k=1}{abbr=3}{K=2} *b*{Time=1 time=2}{time=3} [s]{abbr=1}{ABBR=2}')),
        );
    }

    private static function blocks(string $host, int $count): string
    {
        $source = $host;
        for ($i = 0; $i < $count; $i++) {
            $source .= '{k' . $i . '=x}';
        }

        return $source;
    }
}
