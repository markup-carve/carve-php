<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FootnoteFamily7199Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1?: string}>
     */
    public static function hardBreaks(): array
    {
        return [
            'paragraph' => ['\\[^[\\`[`[[^]\\[]][]\\'],
            'another trailing break' => ['\\[^[\\`[`[[^]\\^]][]\\[\\', '\\[^[\\`[`[[^]\\^]][][\\'],
            'after a paragraph' => ["a\n\\[^[\\`[`[[^]\\[]][]\\"],
            'quote' => ['> \\[^[\\`[`[[^]\\[]][]\\'],
            'list item' => ['- \\[^[\\`[`[[^]\\[]][]\\'],
        ];
    }

    #[DataProvider('hardBreaks')]
    public function testTrailingHardBreakKeepsAuthoredContent(string $source, ?string $expected = null): void
    {
        self::assertSame(($expected ?? $source) . "\n", Carve::format($source . "\n"));
    }

    public function testTemporaryKeyDifferenceKeepsTheSource(): void
    {
        self::assertSame("\\[^[\\`[`[[^]`^[]][]][\n", Carve::format("\\[^[\\`[`[[^]`^[]][]][\n"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function missingLinks(): array
    {
        return [
            'named key' => ['\\[^[\\`[`[[^]\\[]][a]\\[', '\\[^[\\`[`[[^]\\[]][a]['],
            'empty key' => ['\\[^[\\`[`[[^]\\[]][[]\\[', '\\[^[\\`[`[[^]\\[]][[]['],
            'additional bracket' => ['\\[^[\\`[`[[^]\\[][[]\\[', '\\[^[\\`[`[[^]\\[][[]['],
        ];
    }

    #[DataProvider('missingLinks')]
    public function testMissingLinkInTemporaryFormIsWrittenStable(string $source, string $expected): void
    {
        $written = Carve::format($source . "\n");
        self::assertSame($expected . "\n", $written);
        self::assertSame($written, Carve::format($written));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function localDecisions(): array
    {
        return [
            'leading caret text' => ['^\\[^[\\[`[[^]\\[]][]\\[', '^[^[\\[`\\[\\[^\\][]][]['],
            'trailing bracket kind' => ['\\[^[\\`[`[[^]\\^[]][]^[', '\\[^[\\`[`[[^]\\^[]][]^['],
        ];
    }

    #[DataProvider('localDecisions')]
    public function testLocalDecisionsAreWrittenStable(string $source, string $expected): void
    {
        $written = Carve::format($source . "\n");
        self::assertSame($expected . "\n", $written);
        self::assertSame($written, Carve::format($written));
    }

    public function testNeighboringParagraphDoesNotChangeTheSecondGroup(): void
    {
        $first = '\\[^[\\`[`[[^]\\]][]][';
        $second = '\\[^[\\`[`[[^]\\[][[]\\[';
        $expectedSecond = '\\[^[\\`[`[[^]\\[][[][';
        $written = Carve::format($first . "\n\n" . $second . "\n");

        self::assertSame($first . "\n\n" . $expectedSecond . "\n", $written);
        self::assertSame($written, Carve::format($written));
    }
}
