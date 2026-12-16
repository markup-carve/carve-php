<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\TestCase;

final class DestinationRange8275Test extends TestCase
{
    public function testTheRangeIncludesEscapesInTheDestination(): void
    {
        foreach (
            [
                '[a](file:a\)b)' => 'file:a\)b',
                '![a](file:a\(b "caption")' => 'file:a\(b',
                '> [é](file:a\\\\b)' => 'file:a\\\\b',
                '[a](file:(b))' => 'file:(b)',
                '| [a](file:a\|b) |' => 'file:a\|b',
                '[file:x](file:x)' => 'file:x',
                '[a](file:a\)b) file:a)b' => 'file:a\)b',
            ] as $input => $raw
        ) {
            $start = (int)strpos($input, '](') + 2;
            foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
                $range = $result->diagnostics[0]->range;
                self::assertNotNull($range);
                self::assertSame($start, $range->startOffset, $input);
                self::assertSame($start + strlen($raw), $range->endOffset, $input);
            }
        }
    }
}
