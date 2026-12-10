<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125 (carve#6592): a superscript chain whose contents close early behind a reported brace kind. The Stage B
 * escape procedure (carve#6579) keeps the tree; outputs match carve-js.
 */
final class ClosedEarlyCutTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'superscript chain behind a reported brace kind' => [
            '{^^\{^{\{^\{\^^}{^{^\{^\^}^}^}^^}^}',
            '{^^\{^{\{^\{^^}{^{^\{^\^}^}^}^^}^}',
        ];
    }

    #[DataProvider('cases')]
    public function testNothingBehindAnEarlyCloserAsks(string $input, string $expected): void
    {
        $out = Carve::format($input . "\n");
        self::assertSame($expected . "\n", $out);
        self::assertSame(
            TreeEquality::normalize(EngineOracleFixture::load('ClosedEarlyCutTest/trees')[$input]),
            TreeEquality::normalize((new ReadonlyInput())->tree(Carve::parse($out, null, false))),
        );
    }
}
