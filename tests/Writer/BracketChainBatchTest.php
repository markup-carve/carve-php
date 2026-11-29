<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\RoundTrace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BracketChainBatchTest extends TestCase
{
    /**
     * @return array<string, array{int}>
     */
    public static function cases(): array
    {
        return [
            '168 lines' => [168],
            '284 lines' => [284],
            '644 lines' => [644],
        ];
    }

    #[DataProvider('cases')]
    public function testChainReadsBack(int $lines): void
    {
        $source = str_repeat("[a *[a][]*[x]: /u\n", $lines);
        $written = Carve::formatWithDiagnostics($source);
        self::assertSame([], $written->diagnostics);
        self::assertSame($source, $written->source);
    }

    public function testQuotedChainReadsBack(): void
    {
        $source = str_repeat("> [a *[a][]*[x]: /u\n", 168);
        $written = Carve::formatWithDiagnostics($source);
        self::assertSame([], $written->diagnostics);
        self::assertEquals(Carve::parse($source), Carve::parse($written->source));
    }

    public function testPhysicalRoundsDoNotGrowWithChainLength(): void
    {
        foreach ([168 => 60, 644 => 90] as $lines => $limit) {
            $rounds = 0;
            RoundTrace::$hook = static function () use (&$rounds): void {
                $rounds++;
            };
            try {
                Carve::format(str_repeat("[a *[a][]*[x]: /u\n", $lines));
            } finally {
                RoundTrace::$hook = null;
            }
            self::assertLessThan($limit, $rounds, "{$lines} lines");
        }
    }
}
