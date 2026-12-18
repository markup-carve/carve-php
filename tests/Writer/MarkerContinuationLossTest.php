<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class MarkerContinuationLossTest extends TestCase
{
    public function testContinuationCannotSupplyContentOnTheMarkerLine(): void
    {
        $heading = Carve::formatWithDiagnostics("= \r \n  y");
        self::assertSame(['/children/0'], array_column($heading->diagnostics, 'path'));
        $task = Carve::formatWithDiagnostics("- [x] \r \n  y");
        $item = '/children/0/children/0';
        self::assertSame(
            [$item . '/task', $item . '/children/0/children/0/value'],
            array_column($task->diagnostics, 'path'),
        );
    }
}
