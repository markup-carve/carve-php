<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class IndependentLineEndLossesTest extends TestCase
{
    public function testQuotedCellsSurviveOtherLossesAndMissingClosers(): void
    {
        foreach (['csv', 'tsv'] as $format) {
            $open = "{table}\n```{$format}\n\"x\r\"";
            $closed = $open . "\n```\n";
            $parsed = Carve::parseWithLayout($closed);
            self::assertSame($closed, Carve::write($parsed->tree, null, $parsed->layout));
            self::assertSame($closed, Carve::format($open));
            $result = Carve::formatWithDiagnostics($closed . "\nx\r");
            self::assertSame($closed . "\nx\r\n", $result->source);
            self::assertSame(['/children/1/children/0/value'], array_column($result->diagnostics, 'path'));
        }
    }

    public function testIndependentLossesStayOnTheirOwnNodes(): void
    {
        $result = Carve::formatWithDiagnostics("x\r\r\n\n- \r");
        self::assertSame(
            ['/children/0/children/0/value', '/children/1/children/0/children/0/children/0'],
            array_column($result->diagnostics, 'path'),
        );
        $comment = Carve::formatWithDiagnostics("\r\r\nx %% b\r");
        self::assertSame(
            ['/children/0/children/0/value', '/children/0/children/3/value'],
            array_column($comment->diagnostics, 'path'),
        );
        $space = Carve::formatWithDiagnostics("\\ \r\r\nx\r");
        self::assertSame(
            ['/children/0/children/0', '/children/0/children/1/value', '/children/0/children/3/value'],
            array_column($space->diagnostics, 'path'),
        );
    }
}
