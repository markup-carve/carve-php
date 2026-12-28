<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmptyBlockHostTest extends TestCase
{
    /**
     * carve#7756: an empty block is valid only in the glued run of a span or inline extension (C2-I-040, C2-B-193).
     *
     * @return array<string, array{string, int}>
     */
    public static function emptyBlocks(): array
    {
        return [
            'behind strong' => ["*a*{}\n", 1],
            'spaces behind strong' => ["*a*{ }\n", 1],
            'behind a link' => ["[l](u){}\n", 1],
            'link inside a span' => ["[a [l](u){}]{#x}\n", 1],
            'span run' => ["[a]{}{#x}\n", 0],
            'span' => ["[a]{}\n", 0],
            'extension' => [":x[a]{ }\n", 0],
            'no host' => ["a {} b\n", 0],
        ];
    }

    #[DataProvider('emptyBlocks')]
    public function testEmptyBlockBehindANonSpanHost(string $source, int $count): void
    {
        $codes = array_map(static fn ($entry): string => $entry->code->value, Carve::lint($source));
        self::assertSame(array_fill(0, $count, 'inline-attribute-as-text'), $codes);
    }

    /**
     * A 64 KiB line of each shape PCRE ran quadratically or gave up on.
     *
     * @return array<string, array{string, int, string}>
     */
    public static function longLines(): array
    {
        return [
            'quoted closers' => ['{"}"', 16384, ''],
            'open quotes with a final brace' => ['{"a', 21845, '}'],
            'single quotes with a final brace' => ["{'a", 21845, '}'],
        ];
    }

    #[DataProvider('longLines')]
    public function testLongLinesStayLinearAndReport(string $unit, int $count, string $end): void
    {
        // An odd count leaves a quote unmatched, which the scanner reads on another path: keep the parity.
        $small = self::line($unit, intdiv($count, 8) | ($count & 1), $end);
        $source = self::line($unit, $count, $end);
        $codes = array_map(static fn ($entry): string => $entry->code->value, Carve::lint($source));
        self::assertSame(['inline-attribute-as-text'], $codes);

        $excess = Linearity::excess(static fn () => Carve::lint($small), static fn () => Carve::lint($source), 8, 1);
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testAQuadraticLintFails(): void
    {
        $lint = static fn (int $count): array => Carve::lint(self::line('{"}"', $count, ''));

        self::assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($lint, 64, 16));
    }

    private static function line(string $unit, int $count, string $end): string
    {
        return '*a*' . str_repeat($unit, $count) . $end . "\n";
    }
}
