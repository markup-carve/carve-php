<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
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
     * @return array<string, array{string}>
     */
    public static function longLines(): array
    {
        return [
            'quoted closers' => ['*a*' . str_repeat('{"}"', 16384) . "\n"],
            'open quotes with a final brace' => ['*a*' . str_repeat('{"a', 21845) . "}\n"],
            'single quotes with a final brace' => ['*a*' . str_repeat("{'a", 21845) . "}\n"],
        ];
    }

    #[DataProvider('longLines')]
    public function testLongLinesStayLinearAndReport(string $source): void
    {
        $start = hrtime(true);
        $codes = array_map(static fn ($entry): string => $entry->code->value, Carve::lint($source));
        self::assertSame(['inline-attribute-as-text'], $codes);
        self::assertLessThan(60.0, (hrtime(true) - $start) / 1e9);
    }
}
