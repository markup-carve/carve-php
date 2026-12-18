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

    public function testAttributeClosesThePreviousFootnoteDuringRepair(): void
    {
        $input = "[^n]: x\n\n{.c}\n - b\n\n ---l\n^ A";
        $written = Carve::format($input);
        self::assertSame("[^n]: x\n\n{.c}\n - b\n\n ---l\n\\^ A\n", $written);
        self::assertSame(Carve::render($input), Carve::render($written));
    }

    public function testPrewrittenAttributesStayWithTheListAcrossComments(): void
    {
        $input = "[^n]: x\n\n{.c}\n%% c\n%% d\n - b\n\n ---l\n^ A";
        self::assertSame("[^n]: x\n\n{.c}\n%% c\n%% d\n - b\n\n ---l\n\\^ A\n", Carve::format($input));
    }

    public function testClosedListDoesNotRepeatAttributesBelowAComment(): void
    {
        $input = "- a\n\n{.c}\n%% c\n- ```\n---l\n^ A";
        self::assertSame("- a\n\n{.c}\n%% c\n- ```\n  ```\n---l\n\\^ A\n", Carve::format($input));
    }
}
