<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class FenceTitleLineEndTest extends TestCase
{
    public function testCarriageReturnOnlyEndsALineBeforeLineFeed(): void
    {
        foreach (["```\r" => 4, "```\r\r\n" => 4, "``` x y\r" => 8, "``` x y\r\n" => 7] as $source => $end) {
            foreach ([Carve::lint($source), Carve::formatWithDiagnostics($source)->diagnostics] as $entries) {
                $ends = [];
                foreach ($entries as $entry) {
                    if ($entry->code->value === 'fence-title-syntax') {
                        $ends[] = $entry->range?->endOffset;
                    }
                }
                self::assertSame([$end], $ends);
            }
        }
    }
}
