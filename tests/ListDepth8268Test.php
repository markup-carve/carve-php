<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ListDepth8268Test extends TestCase
{
    public function testOnlyMatchingMarkersFitInTheLastSlot(): void
    {
        $pairs = [
            ['-', '*', false], ['-', '-', true], ['1.', '2)', false], ['1.', '2.', true],
            ['a.', 'i.', true], ['i.', 'v.', true], ['i.', 'a.', false],
        ];
        foreach ($pairs as [$first, $next, $matches]) {
            for ($quotes = 194; $quotes <= 199; $quotes++) {
                $source = $first . ' ' . str_repeat('> ', $quotes) . "x\n" . $next . ' y';
                $html = Carve::render($source);
                $this->assertSame($quotes >= ($matches ? 198 : 197), str_contains($html, "x\n" . $next . ' y</p>'));
            }
        }
    }
}
