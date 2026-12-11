<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WhitespaceCoalescedSourceTest extends TestCase
{
    public function testSourcedForeignTextKeepsItsLastOwnerAfterUnsourcedPrefix(): void
    {
        $html = "<p>a<math><mi>a </mi></math>\nb</p>";
        $result = Carve::importDocument($html);
        $losses = array_values(array_filter(
            $result->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized',
        ));

        self::assertSame("aa\nb\n", $result->source);
        self::assertCount(1, $losses);
        self::assertSame(['#text', 14, 16], [
            $losses[0]->foreignType,
            $losses[0]->range?->startOffset,
            $losses[0]->range?->endOffset,
        ]);
    }
}
