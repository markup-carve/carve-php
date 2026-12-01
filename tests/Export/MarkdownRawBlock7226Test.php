<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class MarkdownRawBlock7226Test extends TestCase
{
    private static function markdown(string $source): string
    {
        return Carve::writeTo('markdown', Carve::parse($source));
    }

    public function testReportedRootAndQuotedRawBlocks(): void
    {
        self::assertSame("b\n\nafter\n", self::markdown("```=html\nb\n\n```\n\nafter"));
        self::assertSame("> b\n>\n>\n> after\n", self::markdown("> ```=html\n> b\n>\n> ```\n>\n> after"));
    }

    public function testThousandPayloadsWithAdjacentBlocksAndQuoteDepth(): void
    {
        $values = ['a', 'b', 'word', '42', 'é', '&', '<b>', 'one two', 'x-y', 'end'];
        $nexts = ['after', 'tail', 'word', '42', 'é', 'next', 'x-y', 'two words', 'end', 'z'];
        $checked = 0;
        foreach ($values as $value) {
            foreach (range(0, 9) as $blanks) {
                foreach ($nexts as $next) {
                    $escaped = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
                    $source = "```=html\n{$value}\n" . str_repeat("\n", $blanks) . "```\n\n{$next}";
                    self::assertSame("{$escaped}\n\n{$next}\n", self::markdown($source), $source);
                    $quoted = "> ```=html\n> {$value}\n" . str_repeat(">\n", $blanks) . "> ```\n>\n> {$next}";
                    self::assertSame("> {$escaped}\n" . str_repeat(">\n", $blanks + 1) . "> {$next}\n", self::markdown($quoted), $quoted);
                    $checked++;
                }
            }
        }
        self::assertSame(1000, $checked);
    }

    public function testQuotedAuthoredEmptyLinesAndNestedContainers(): void
    {
        for ($blanks = 0; $blanks < 4; $blanks++) {
            $source = "> ```=html\n> b\n" . str_repeat(">\n", $blanks) . "> ```\n>\n> after";
            self::assertSame("> b\n" . str_repeat(">\n", $blanks + 1) . "> after\n", self::markdown($source), $source);
        }
        self::assertSame("before\n\nb\n\nafter\n", self::markdown("before\n\n```=html\nb\n\n```\n\nafter"));
    }
}
