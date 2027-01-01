<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\Hub\GfmTableNoteLabels;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

final class GfmTableNoteLabelsLinearity7806Test extends TestCase
{
    public function testRowsLikeDelimiterRowsAreLinear(): void
    {
        $small = $this->input(300);
        $large = $this->input(300 * 8);

        $excess = Linearity::excess(
            static fn () => GfmTableNoteLabels::of($small),
            static fn () => GfmTableNoteLabels::of($large),
            8,
            1,
        );

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    private function input(int $count): string
    {
        return "[^a]: x\n\n| a[^a] | b |\n" . str_repeat("| --- | --- |\n", $count);
    }
}
