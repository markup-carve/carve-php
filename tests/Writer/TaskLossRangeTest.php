<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use PHPUnit\Framework\TestCase;

final class TaskLossRangeTest extends TestCase
{
    public function testLossNamesTheAuthoredCheckbox(): void
    {
        foreach (['- [x] ', '1. [ ] ', '> - [X] ', "猫\n\n- [ ] ", ' - [ ] ', '-{.abc} [x] '] as $prefix) {
            $written = Carve::formatWithDiagnostics($prefix . "\r");
            $start = strlen($prefix) - 4;
            self::assertStringEndsWith('/task', (string)$written->diagnostics[0]->path);
            self::assertEquals(new ByteRange($start, $start + 3), $written->diagnostics[0]->range, $prefix);
        }
    }
}
