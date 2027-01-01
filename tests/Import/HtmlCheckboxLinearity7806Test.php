<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

final class HtmlCheckboxLinearity7806Test extends TestCase
{
    public function testCheckboxesOfOneItemAreLinear(): void
    {
        $small = $this->input(2_000);
        $large = $this->input(2_000 * 16);

        $excess = Linearity::excess(
            static fn () => Carve::importDocument($small),
            static fn () => Carve::importDocument($large),
            16,
            1,
        );

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    private function input(int $count): string
    {
        return '<ul><li>' . str_repeat('<input type=checkbox>', $count) . ' a</li></ul>';
    }
}
