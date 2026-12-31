<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A terminal draws a tab up to its next tab stop, so a tab in a cell of an ANSI table is one space.
 */
final class AnsiTableCellTab8936Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cells(): array
    {
        return [
            'text' => ["a\tb", 'a b     '],
            'code span' => ["`a\tb`", 'a b     '],
            'math' => ["$`a\tb`", 'a b     '],
            'strong' => ["*a\tb*", 'a b     '],
            'each tab of a run' => ["`a\t\tb`", 'a  b    '],
            'beside a wide character' => ["漢\tb", '漢 b    '],
        ];
    }

    #[DataProvider('cells')]
    public function testATabInACellIsOneSpace(string $cell, string $written): void
    {
        $tree = Carve::parse("| {$cell} | c |\n| abcdefgh | z |\n");

        self::assertSame(
            "┌──────────┬───┐\n│ {$written} │ c │\n│ abcdefgh │ z │\n└──────────┴───┘\n",
            (new AnsiExporter(false))->export($tree)->output,
        );
        $colored = (new AnsiExporter())->export($tree)->output;
        self::assertStringNotContainsString("\t", $colored);
    }

    public function testATabInAHeaderCellIsOneSpace(): void
    {
        $tree = Carve::parse("|= a\tb |= c |\n| abcdefgh | z |\n");

        self::assertSame(
            "┌──────────┬───┐\n│ a b      │ c │\n├──────────┼───┤\n│ abcdefgh │ z │\n└──────────┴───┘\n",
            (new AnsiExporter(false))->export($tree)->output,
        );
    }

    public function testATabOutsideATableStays(): void
    {
        self::assertSame("a\tb\n", (new AnsiExporter(false))->export(Carve::parse("`a\tb`\n"))->output);
    }
}
