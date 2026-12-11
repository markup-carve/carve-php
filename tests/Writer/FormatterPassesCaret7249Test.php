<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormatterPassesCaret7249Test extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function thresholdCounts(): iterable
    {
        yield 'below 64 KiB' => [16383];
        yield 'at 64 KiB' => [16384];
        yield 'above 64 KiB' => [16385];
    }

    #[DataProvider('thresholdCounts')]
    public function testHostlessCaptionLinesKeepTheirCaretAcrossTheMemoryGate(int $lines): void
    {
        $result = Carve::formatWithDiagnostics(str_repeat("^ c\n", $lines));

        self::assertSame(str_repeat("\\^ c\n", $lines), $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testStableEscapedQuoteLinesSettleBeforeFurtherPasses(): void
    {
        $source = str_repeat("\\> x\n", 13108);
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
