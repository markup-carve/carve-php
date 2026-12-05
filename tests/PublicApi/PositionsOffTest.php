<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class PositionsOffTest extends TestCase
{
    public function testTheThreeParseCallsCanReturnTheSameTreeWithoutPositions(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $withPositions = Carve::parse($source);
        $withoutPositions = Carve::parse($source, positions: false);
        $json = Carve::encodeTree($withoutPositions);

        self::assertStringContainsString('"pos":', Carve::encodeTree($withPositions));
        self::assertStringNotContainsString('"pos":', $json);
        self::assertSame(Carve::render($withPositions), Carve::render($withoutPositions));
        self::assertSame(Carve::write($withPositions), Carve::write($withoutPositions));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithDiagnostics($source, positions: false)->tree));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithLayout($source, positions: false)->tree));
    }
}
