<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TaskCarriageReturnTest extends TestCase
{
    public function testCheckboxBecomesLiteralText(): void
    {
        foreach (['- [ ] ', '- [x] ', '1. [X] '] as $prefix) {
            $written = Carve::formatWithDiagnostics($prefix . "\r");
            $item = '/children/0/children/0';
            self::assertSame(
                [$item . '/task', $item . '/children/0/children/0/value'],
                array_column($written->diagnostics, 'path'),
            );
            foreach ($written->diagnostics as $entry) {
                self::assertSame('field-unspellable', $entry->code->value);
            }
        }
    }

    public function testSurvivingTaskKeepsItsField(): void
    {
        $written = Carve::formatWithDiagnostics("- [ ] x\r");
        self::assertSame(['/children/0/children/0/children/0/children/0/value'], array_column($written->diagnostics, 'path'));
    }
}
