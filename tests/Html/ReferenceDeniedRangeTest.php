<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ReferenceDeniedRangeTest extends TestCase
{
    public function testFirstDefinitionOwnsTheRangeAndEachUseOwnsItsPath(): void
    {
        foreach (['[a][r]', '![a][r]', '[file:x][r]'] as $use) {
            foreach (["$use\n\n[r]: file:x", "[r]: file:x\n\n$use", "[r]: file:x\n\n$use\n\n[r]: file:y"] as $source) {
                $start = strpos($source, ']: file:x') + 3;
                $result = Carve::renderWithDiagnostics($source);
                $denied = array_values(array_filter($result->diagnostics, fn ($d) => $d->code->value === 'destination-denied'))[0];
                self::assertSame($start, $denied?->range?->startOffset);
                self::assertSame($start + 6, $denied->range?->endOffset);
                self::assertMatchesRegularExpression('~/children/\d+/children/0/(href|src)$~', (string)$denied->path);
            }
        }
    }
}
