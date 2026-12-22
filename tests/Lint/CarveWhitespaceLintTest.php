<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lint rules read a gap as the parser does: a space, a tab or a line break, never another control or Unicode space.
 */
final class CarveWhitespaceLintTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function others(): iterable
    {
        $spaces = ["\0", "\v", "\f", "\u{85}", "\u{A0}", "\u{1680}", "\u{2003}", "\u{2028}", "\u{202F}", "\u{3000}", "\u{FEFF}"];
        foreach ($spaces as $space) {
            yield bin2hex($space) => [$space];
        }
    }

    #[DataProvider('others')]
    public function testAnotherSpaceIsNoGap(string $space): void
    {
        self::assertSame(['snippet-definition-id'], self::codes("{\$v #i}: {$space}"));
        self::assertSame(['carve-version-unsupported'], self::codes("---\ncarve:{$space}\n---"));
        self::assertSame([], self::codes("<a{$space}>"));
        self::assertSame([], self::codes("<a{$space}b>"));
        self::assertSame([], self::codes("</a{$space}>"));
        self::assertSame([], self::codes("||\n:{$space}a"));
        self::assertSame([], self::codes("||\nTable{$space}:"));
        self::assertSame(['caption-looking-paragraph'], self::codes("||\n:\t{$space}a"));
        if ($space !== "\0") {
            self::assertSame("<a{$space}b>\n", Carve::format("<a{$space}b>"));
        }
    }

    #[DataProvider('others')]
    public function testOnlyANoBreakSpaceIsAlsoAnEmphasisNeighbor(string $space): void
    {
        if ($space === "\u{A0}") {
            self::assertSame(['unclosed-inline-emphasis'], self::codes("x{$space}/a b"));
            self::assertSame("x{$space}\\/a b\n", Carve::format("x{$space}/a b"));

            return;
        }
        self::assertSame([], self::codes("x{$space}/a b"));
        if ($space !== "\0") {
            self::assertSame("x{$space}/a b\n", Carve::format("x{$space}/a b"));
        }
    }

    public function testASpaceAndATabAreGaps(): void
    {
        foreach ([' ', "\t"] as $space) {
            self::assertSame([], self::codes("{\$v #i}: {$space}"));
            self::assertSame([], self::codes("{\$v #i}: {$space}\r\n"));
            self::assertSame(['bare-html-tag'], self::codes("<a{$space}>"));
            self::assertSame(['bare-html-tag'], self::codes("</a{$space}>"));
            self::assertSame(['caption-looking-paragraph'], self::codes("||\n:{$space}a"));
            self::assertSame(['caption-looking-paragraph'], self::codes("||\nTable{$space}:"));
            self::assertSame(['unclosed-inline-emphasis'], self::codes("x{$space}/a b"));
        }
    }

    /**
     * @return list<string>
     */
    private static function codes(string $source): array
    {
        return array_values(array_map(static fn (Diagnostic $d): string => $d->code->value, Carve::lint($source)));
    }
}
