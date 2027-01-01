<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

final class HtmlReferenceFormLinearity7806Test extends TestCase
{
    public function testCollapsedReferencesWithAHyphenInTheKeyAreLinear(): void
    {
        $small = $this->input(100);
        $large = $this->input(100 * 16);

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
        $links = '';
        for ($id = 1; $id <= $count; $id++) {
            $links .= '<a href="u" data-carve-ref="a-' . $id . '" data-carve-ref-collapsed>a-' . $id . '</a> ';
        }

        return '<p>' . $links . '</p>';
    }
}
