<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

final class HtmlFootnoteSectionLinearity7806Test extends TestCase
{
    public function testFootnoteSectionsAreLinear(): void
    {
        $small = $this->input(150);
        $large = $this->input(150 * 16);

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
        $sections = '<p>a</p>';
        for ($id = 1; $id <= $count; $id++) {
            $sections .= '<section role="doc-endnotes"><hr><ol><li id="fn' . $id . '"><p>n</p></li></ol></section>';
        }

        return $sections;
    }
}
