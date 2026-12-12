<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BareHighlightOperators8109Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function operators(): array
    {
        return [
            'spaceship' => ["a<=>b, x <=> y\n"],
            'adjacent comparison signs' => ["f >=> g, f <=< g, x =>= y\n"],
            'operator opener' => ["a =>b= c\n"],
            'operator closer' => ["a =b=> c\n"],
            'autolink boundary' => ["=a=<https://example.com>\n"],
            'xref boundary' => ["=a=</#ref>\n"],
        ];
    }

    #[DataProvider('operators')]
    public function testOperatorMarksStayAsTyped(string $source): void
    {
        self::assertSame($source, Carve::format($source));
        self::assertSame([], self::highlightFindings($source));
    }

    public function testAnOperatorCloserDoesNotHideTheNextOrdinaryPair(): void
    {
        $source = "a =b=> c\n\nx =h= c\n";
        self::assertSame([12], self::highlightFindings($source));
        self::assertSame("a =b=> c\n\nx \\=h= c\n", Carve::format($source));
    }

    public function testSmartComparisonBeforeTextDoesNotConsumeAnOrdinaryPair(): void
    {
        foreach (["z !=s and d =h= end\n", "p>=n and t =h= end\n"] as $source) {
            self::assertCount(1, self::highlightFindings($source));
            self::assertSame(str_replace(' =h=', ' \\=h=', $source), Carve::format($source));
        }
    }

    public function testAttributedAutolinkDoesNotMaskAnOrdinaryPair(): void
    {
        $source = "<https://a.b>{.c}=h=\n";
        self::assertSame([17], self::highlightFindings($source));
        self::assertSame("<https://a.b>{.c}\\=h=\n", Carve::format($source));
    }

    public function testAnInlineBoundarySkipsTheOperatorPairButKeepsTheNextPair(): void
    {
        $source = "<https://a.b>=h= c =q=\n";
        self::assertSame([19], self::highlightFindings($source));
        self::assertSame("<https://a.b>=h= c \\=q=\n", Carve::format($source));
    }

    /**
     * @return list<int>
     */
    private static function highlightFindings(string $source): array
    {
        $offsets = [];
        foreach (Carve::lint($source, Opts::of(['upgrade' => true])) as $entry) {
            if ($entry->code->value === 'deprecated-bare-highlight') {
                $offsets[] = $entry->range?->startOffset;
            }
        }

        return $offsets;
    }
}
