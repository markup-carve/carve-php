<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class OpenerLineEndingTest extends TestCase
{
    public function testNestedFigureOpenerExcludesTheLineEnding(): void
    {
        foreach (["\r\n", " \t\r\n", "\n"] as $ending) {
            $source = "::: figure\r\n::: figure" . $ending . ":::\r\n:::\r\n";
            $findings = Carve::lint($source);
            self::assertCount(2, $findings);
            self::assertSame('figure-group-nested', $findings[1]->code->value);
            self::assertSame('/children/0/children/0', $findings[1]->path);
            self::assertSame(12, $findings[1]->range?->startOffset);
            self::assertSame(25 + strlen($ending), $findings[1]->range?->endOffset);
        }
    }
}
