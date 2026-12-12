<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlEmptyRow7338Test extends TestCase
{
    public function testMalformedRowReportsBothLosses(): void
    {
        if (!class_exists('Dom\\HTMLDocument')) {
            $this->markTestSkipped('Fostered row text needs the HTML5 parser');
        }
        $result = Carve::importDocument('<table><tr>x</tr></table>');
        self::assertSame("x\n\n||\n", $result->source);
        self::assertSame(
            ['field-unspellable', 'structure-unspellable'],
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testEmptyRowInNestedTableReportsColumnLoss(): void
    {
        $result = Carve::importDocument('<div><table><tbody><tr>word</tr></tbody></table></div>');
        self::assertContains('field-unspellable', array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }
}
