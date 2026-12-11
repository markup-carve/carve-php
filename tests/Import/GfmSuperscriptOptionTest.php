<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmSuperscriptOptionTest extends TestCase
{
    public function testOptInPairsAndLiteralContexts(): void
    {
        $cases = [
            'x^2^ end' => "x{^2^} end\n",
            '`^x^` ^y^' => "`^x^` {^y^}\n",
            'a \\^b^ c' => "a ^b^ c\n",
            'a [^x] b [^y]' => "a \\[^x] b \\[^y]\n",
            '[x](/ü.png)' => "[x](/ü.png)\n",
        ];
        foreach ($cases as $input => $expected) {
            $actual = Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'superscript' => true]))->source;
            self::assertSame($expected, $actual, $input);
        }
        self::assertSame("x^2^ end\n", Carve::importDocument('x^2^ end', ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testDjotRefusesTheOption(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('^x^', ...Opts::import(['from' => 'djot', 'superscript' => true]));
    }
}
