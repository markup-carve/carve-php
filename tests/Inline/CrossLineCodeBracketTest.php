<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6217: a note-plan reading hidden by a code span still governs later caret brackets.
 */
final class CrossLineCodeBracketTest extends TestCase
{
    public function testFullLinkStartsAfterTheFirstBracket(): void
    {
        $input = str_repeat("\\[^[`[[^[]][\n", 7);
        $document = Carve::parse($input);
        self::assertNotNull($document->children);
        $paragraph = $document->children[0];
        self::assertNotNull($paragraph->children);
        $children = $paragraph->children;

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
            array_map(static fn (Node $child): array => [
                $child->type,
                $child->start,
                $child->end,
            ], $children),
        );
        self::assertNotNull($children[7]->children);
        $this->assertSame('^[]', $children[7]->children[0]->f['value']);
    }

    public function testTheSamePairingInsideListAndQuoteContent(): void
    {
        $list = "- \\[^[`[[^[]][\n  z:\\[^[`[[^[]][ `q`\n" . str_repeat("  \\[^[`[[^[]][\n", 5);
        $quote = str_repeat("> \\[^[`[[^[]][\n", 6) . "> !\\[^[`[[^[]][ x\n";

        $this->assertSame([24, 25, 89], self::linkStarts(Engine::parse($list)));
        $this->assertSame([22, 23, 83], self::linkStarts(Engine::parse($quote)));
    }

    /**
     * @return array<int>
     */
    private static function linkStarts(Node $node): array
    {
        $starts = [];
        $pending = [$node];
        while ($pending !== []) {
            $current = array_pop($pending);
            if ($current->type === 'link') {
                $starts[] = $current->start;
            }
            foreach ($current->children ?? [] as $child) {
                $pending[] = $child;
            }
        }
        sort($starts, SORT_NUMERIC);

        return $starts;
    }
}
