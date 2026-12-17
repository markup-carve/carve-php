<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ConsecutiveDashRunTest extends TestCase
{
    public function testOnlyACompleteRunCanConsumeTheLiteralHyphen(): void
    {
        $cases = [
            '{/x --------------\- --------------\-/} q' => '{/x --------------\- --------------\-/} q',
            '*x --------------\- --------------\-* q' => '{*x --------------\- --------------\-*} q',
            '/x --------\---------\-.../ q' => '/x --------\---------\-.../ q',
            '*x --------\---------\-...* q' => '*x --------\---------\-...* q',
            '/x --------\---\---------\-.../ q' => '/x --------\---\---------\-.../ q',
            '/x ----\----\- --------\-/ q' => '/x ----\----\- --------\-/ q',
            'x -------\---------\-\-' => 'x -------\---------\--',
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected . "\n", Carve::format($input . "\n"));
            self::assertSame($expected . "\n", Carve::write(Carve::parse($input . "\n")));
        }
    }
}
