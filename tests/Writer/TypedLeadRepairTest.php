<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TypedLeadRepairTest extends TestCase
{
    public function testRepairKeepsTheClosedContainerAboveTheParagraph(): void
    {
        foreach (['^ A' => '\\^ A', '^' => '^'] as $tail => $escaped) {
            $input = "- ```\n---l\n" . $tail;
            $expected = "- ```\n  ```\n---l\n" . $escaped . "\n";
            self::assertSame($expected, Carve::format($input));
            self::assertSame($expected, Carve::format($expected));
            self::assertSame(Carve::render($input), Carve::render($expected));
        }
    }
}
