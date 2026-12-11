<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ImpliedTableRange7119Test extends TestCase
{
    public function testLaterRowTokenDoesNotHideTheCellThatInsertedItsGroup(): void
    {
        $result = Carve::importDocument('<table><td rowspan="3">x</td><tr><td>y</td></tr></table>');
        $repair = null;
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired' && $entry->foreignType === 'tbody') {
                $repair = $entry;

                break;
            }
        }

        self::assertNotNull($repair);
        self::assertSame(7, $repair->range?->startOffset);
        self::assertSame(48, $repair->range?->endOffset);
    }
}
