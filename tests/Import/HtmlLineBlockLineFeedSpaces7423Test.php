<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockLineFeedSpaces7423Test extends TestCase
{
    /**
     * @var string
     */
    private const AROUND = 'HTML whitespace around a line ending removed';

    /**
     * @var string
     */
    private const EDGE = 'Whitespace at the edge of a block removed';

    public function testKeepsNoBreakSpacesBeforeStanzaEndLineFeed(): void
    {
        [$kept] = self::read('y&nbsp;&nbsp;');

        self::assertSame([$kept, [[self::AROUND, 52, 67], [self::EDGE, 52, 67]]], self::read("y&nbsp;&nbsp;\n "));
        self::assertSame([$kept, [[self::EDGE, 52, 66]]], self::read("y&nbsp;&nbsp;\n"));
    }

    #[DataProvider('gaps')]
    public function testReadsLineFeedsAndSpacesAfterBreakAsOneLineFeed(string $gap): void
    {
        [$source, $entries] = self::read('a<br>' . $gap . 'b');

        self::assertSame("::: |\na\nb\n:::\n", $source);
        self::assertSame([self::AROUND], array_values(array_intersect(array_column($entries, 0), [self::AROUND])));
    }

    /**
     * @return array<array{string}>
     */
    public static function gaps(): array
    {
        return [[" \n"], ["\n\n"], ["\n \n"], ["\t\n"], [" \n "], ["\r\n\r\n"], ["\n "], [" <!--c-->\n"]];
    }

    public function testReportsWhitespaceAfterBreakAtItsText(): void
    {
        self::assertSame([[self::AROUND, 57, 60]], self::read("a<br> \nb")[1]);
    }

    public function testKeepsRenderLineFeedSilentAndLoneSpaceAsContent(): void
    {
        self::assertSame(["::: |\na\nb\n:::\n", []], self::read("a<br>\nb"));
        self::assertSame(["::: |\na\n b\n:::\n", []], self::read('a<br> b'));
        self::assertSame(["::: |\na\n/b/\n:::\n", []], self::read("a<br>\n<em>b</em>"));
    }

    /**
     * @return array{string, array<array{string, int, int}>}
     */
    private static function read(string $body): array
    {
        $result = Carve::importDocument('<div class="line-block" data-carve-line-block=""><p>' . $body . '</p></div>');

        return [
            $result->source, array_map(
                static fn ($entry): array => [$entry->message, $entry->range?->startOffset, $entry->range?->endOffset],
                $result->diagnostics,
            ),
        ];
    }
}
