<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlRepairedBreak7324Test extends TestCase
{
    public function testRepairedTerminalBreakOwnsNormalizationWithoutARange(): void
    {
        $result = Carve::importDocument('<svg><br onclick=x>v</br></svg>');
        $losses = array_values(array_filter(
            $result->diagnostics,
            static fn ($entry): bool => $entry->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $losses);
        self::assertSame('br', $losses[0]->foreignType);
        self::assertNull($losses[0]->range);
    }

    public function testOrdinaryTerminalBreakRetainsItsInputRange(): void
    {
        $losses = array_values(array_filter(
            Carve::importDocument('<p>x<br></p>')->diagnostics,
            static fn ($entry): bool => $entry->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $losses);
        self::assertSame([4, 8], [$losses[0]->range?->startOffset, $losses[0]->range?->endOffset]);
    }
}
