<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve#7136: an item without a checkbox keeps data-task-state (C2-M-032, C2-M-053).
 * Port of carve-js import/test/html-task-state-5854.test.ts.
 */
final class PlainItemTaskState7136Test extends TestCase
{
    public function testAttributeIsKeptAsKey(): void
    {
        $result = Carve::importDocument('<ul><li data-task-state="-">plain</li></ul>');
        self::assertSame("-{data-task-state=-} plain\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testTaskItemStillReadsItIntoItsMark(): void
    {
        $result = Carve::importDocument('<ul><li data-task-state="x"><input type="checkbox"> t</li></ul>');
        self::assertSame("- [x] t\n", $result->source);
    }
}
