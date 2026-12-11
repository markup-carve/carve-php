<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlRowspanRange6853Test extends TestCase
{
    public function testImplicitRowKeepsAuthoredGroupRange(): void
    {
        $result = Carve::importDocument('<table><tbody><td rowspan="2">x</td></tbody></table>');
        $repairs = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired') {
                $repairs[] = $entry;
            }
        }
        self::assertCount(1, $repairs);
        if ($repairs[0]->message === 'Non-row child in table group') {
            self::assertSame('td', $repairs[0]->foreignType);

            return;
        }
        self::assertSame(7, $repairs[0]->range?->startOffset);
        self::assertSame(44, $repairs[0]->range?->endOffset);
        self::assertSame('tbody', $repairs[0]->foreignType);
    }

    public function testImplicitRowDoesNotBorrowNextRowToken(): void
    {
        $result = Carve::importDocument('<table><tbody><td rowspan="3">x</td><tr><td>y</td></tr></tbody></table>');
        $repairs = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired') {
                $repairs[] = $entry;
            }
        }
        self::assertCount(1, $repairs);
        if ($repairs[0]->message === 'Non-row child in table group') {
            self::assertSame('td', $repairs[0]->foreignType);

            return;
        }
        self::assertSame(7, $repairs[0]->range?->startOffset);
        self::assertSame(63, $repairs[0]->range?->endOffset);
        self::assertSame('tbody', $repairs[0]->foreignType);
    }

    public function testImplicitRowDoesNotBorrowEarlierUnrelatedRowToken(): void
    {
        $result = Carve::importDocument('<tr></tr><table><tbody><td rowspan="2">x</td></tbody></table>');
        $repairs = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired') {
                $repairs[] = $entry;
            }
        }
        self::assertCount(1, $repairs);
        if ($repairs[0]->message === 'Non-row child in table group') {
            self::assertSame('td', $repairs[0]->foreignType);

            return;
        }
        self::assertSame(16, $repairs[0]->range?->startOffset);
        self::assertSame(53, $repairs[0]->range?->endOffset);
        self::assertSame('tbody', $repairs[0]->foreignType);
    }

    public function testImplicitGroupDoesNotBorrowEarlierUnrelatedRowToken(): void
    {
        $result = Carve::importDocument('<tr></tr><table><td rowspan="2">x</td></table>');
        $repairs = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired') {
                $repairs[] = $entry;
            }
        }
        self::assertCount(1, $repairs);
        self::assertSame(16, $repairs[0]->range?->startOffset);
        self::assertSame(38, $repairs[0]->range?->endOffset);
        self::assertSame('tbody', $repairs[0]->foreignType);
    }

    public function testBodyRowAfterInferredHeadOwnsItsRepair(): void
    {
        $html = '<table><tr><th>head</th></tr><tr><td rowspan="3">body</td></tr></table>';
        $result = Carve::importDocument($html);
        $repairs = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-structure-repaired') {
                $repairs[] = $entry;
            }
        }
        self::assertCount(1, $repairs);
        $rowStart = strpos($html, '<tr>', strpos($html, '</tr>') + 5);
        self::assertSame($rowStart, $repairs[0]->range?->startOffset);
        self::assertSame(strpos($html, '</tr>', $rowStart) + 5, $repairs[0]->range?->endOffset);
    }
}
