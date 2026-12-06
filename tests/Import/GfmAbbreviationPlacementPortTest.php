<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportLosses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a GFM abbreviation definition lands (carve#7065). Where carve-php 0.1.18 and carve-js 0.1.17 differ, the
 * expected source is carve-js main (`import/test/port-abbreviation-7065.test.ts`).
 */
final class GfmAbbreviationPlacementPortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function placements(): array
    {
        return [
            'consecutive code-span expansions' => ["*[A]: `c`\n*[B]: `c`\n\nA B\n", "*[A]: `c`\n\n*[B]: `c`\n\nA B\n"],
            'strong expansion stays text' => ["*[A]: **b**\n\nA\n", "\\*[A]: *b*\n\nA\n"],
            'strong expansion after a definition' => ["*[A]: x\n*[B]: **b**\n\nA B\n", "*[A]: x\n\n\\*[B]: *b*\n\nA B\n"],
            'definition after a heading' => ["# Head\n*[A]: x\nA\n", "= Head\n\n*[A]: x\n\nA\n"],
            'definition below paragraph text' => ["Text A\n*[A]: x\n", "Text A\n\n*[A]: x\n"],
            'definition between paragraph lines' => ["Text\n*[A]: x\nmore A\n", "Text\nmore A\n\n*[A]: x\n"],
            'leading and middle definitions' => [
                "*[A]: x\nText\n*[B]: y\nmore A B\n",
                "*[A]: x\n\nText\nmore A B\n\n*[B]: y\n",
            ],
            'quoted definition below quoted text' => ["> Text A\n> *[A]: x\n", "> Text A\n\n*[A]: x\n"],
            'quoted definition before a paragraph' => ["> *[A]: x\n> A\n\nAfter.\n", "> A\n\n*[A]: x\n\nAfter.\n"],
            'ordered marker below a definition' => ["*[A]: x\n2. bar\n\nA\n", "*[A]: x\n\n2\\. bar\n\nA\n"],
            'indented line below a definition' => ["*[A]: x\n    code A\n", "*[A]: x\n\ncode A\n"],
            'setext underline below definitions' => ["*[A]: x\n*[C]: z\n---\n\nA C\n", "== *[A]: x\n   *[C]: z\n\nA C\n"],
            'unclosed code span before a heading' => ["*[A]: `foo\n# bar`\n\nA\n", "*[A]: `foo\n\n= bar`\n\nA\n"],
            'fence opened on a list marker line' => [
                "- ```\n  *[A]: `foo\n  bar`\n  ```\n\nA\n",
                "- ```\n  *[A]: `foo\n  bar`\n  ```\n\nA\n",
            ],
            'quote holding only a definition' => ["> *[A]: x\n\nA\n", ">\n\n*[A]: x\n\nA\n"],
            'list definition before a paragraph' => [
                "- *[A]: x\n  A\n- two\n\nAfter.\n",
                "- A\n- two\n\n*[A]: x\n\nAfter.\n",
            ],
        ];
    }

    #[DataProvider('placements')]
    public function testDefinitionPlacementFollowsCarveJs(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertSame($expected, $result->source);
        self::assertSame([], ImportLosses::codes($result));
    }
}
