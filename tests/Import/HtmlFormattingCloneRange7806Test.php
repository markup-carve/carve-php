<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-081: a formatting element the parser reopens has no tag of its own and takes none from a later element.
 */
final class HtmlFormattingCloneRange7806Test extends TestCase
{
    /**
     * @return array<string, array{string, list<array{int, int}>}>
     */
    public static function documents(): array
    {
        $one = '<b><p></b>x </p>';

        return [
            'one paragraph' => [$one, [[10, 12]]],
            'two paragraphs' => [$one . $one, [[10, 12], [26, 28]]],
            'more equal tags than the parser reopens' => [
                str_repeat($one, 5), [[10, 12], [26, 28], [42, 44], [58, 60], [74, 76]],
            ],
        ];
    }

    /**
     * @param string $html
     * @param list<array{int, int}> $expected
     */
    #[DataProvider('documents')]
    public function testTextRanges(string $html, array $expected): void
    {
        self::assertSame($expected, $this->textRanges($html));
    }

    public function testTextBehindAReopenedElement(): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('libxml reopens no element and reads one text here');
        }
        self::assertSame([[19, 21], [36, 37]], $this->textRanges('<p><b>a</p><p>b</b>x </p><p><b>c</b> </p>'));
    }

    /**
     * @return list<array{int, int}>
     */
    private function textRanges(string $html): array
    {
        $ranges = [];
        foreach (Carve::importDocument($html)->diagnostics as $entry) {
            if ($entry->foreignType === '#text' && $entry->range !== null) {
                $ranges[] = [$entry->range->startOffset, $entry->range->endOffset];
            }
        }

        return $ranges;
    }
}
