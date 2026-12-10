<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6217: a note-plan reading hidden by a code span still governs later caret brackets.
 */
final class CrossLineCodeBracketTest extends TestCase
{
    public function testFullLinkStartsAfterTheFirstBracket(): void
    {
        $input = str_repeat("\\[^[`[[^[]][\n", 7);
        $document = json_decode(Carve::encodeTree(Carve::parse($input)), true, 512, JSON_THROW_ON_ERROR);
        $children = $document['children'][0]['children'];

        $this->assertSame(
            [
                ['text', 0, 2],
                ['inline_footnote', 2, 50],
                ['text', 50, 51],
                ['soft_break', 51, 52],
                ['text', 52, 56],
                ['code', 56, 70],
                ['text', 70, 71],
                ['link', 71, 88],
                ['text', 88, 90],
            ],
            array_map(static fn (array $child): array => [
                $child['type'],
                $child['pos']['startOffset'],
                $child['pos']['endOffset'],
            ], $children),
        );
        $this->assertSame('^[]', $children[7]['children'][0]['value']);
    }

    public function testTheSamePairingInsideListAndQuoteContent(): void
    {
        $list = "- \\[^[`[[^[]][\n  z:\\[^[`[[^[]][ `q`\n" . str_repeat("  \\[^[`[[^[]][\n", 5);
        $quote = str_repeat("> \\[^[`[[^[]][\n", 6) . "> !\\[^[`[[^[]][ x\n";

        $this->assertSame([24, 25, 89], self::linkStarts(Carve::parse($list)));
        $this->assertSame([22, 23, 83], self::linkStarts(Carve::parse($quote)));
    }

    /**
     * @return array<int>
     */
    private static function linkStarts(Document $document): array
    {
        $starts = [];
        $pending = [json_decode(Carve::encodeTree($document), true, 512, JSON_THROW_ON_ERROR)];
        while ($pending !== []) {
            $current = array_pop($pending);
            if ($current['type'] === 'link') {
                $starts[] = $current['pos']['startOffset'];
            }
            foreach ($current['children'] ?? [] as $child) {
                $pending[] = $child;
            }
        }
        sort($starts, SORT_NUMERIC);

        return $starts;
    }
}
