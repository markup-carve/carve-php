<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6182, C2-W-088: a fence line is a line kind, so the colon behind an escaped `[^1]` takes no backslash.
 */
final class FootnoteShapedColon6182Test extends TestCase
{
    public function testConformanceHtml29Text(): void
    {
        $html = "Text[^1].\n\n::: footnotes \"Notes\"\n:::\n\n[^1]: A note.\n\n::: footnotes\n:::\n";

        self::assertSame(
            "Text\\[^1].\n\\::: footnotes \\\"Notes\\\"\n\\:::\n\\[^1]: A note.\n\\::: footnotes\n\\:::\n",
            Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source,
        );
    }

    public function testFenceAboveFootnoteShape(): void
    {
        $tree = [

            'type' => 'document',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => ':::'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => '[^1]: x'],
                    ],
                ],
            ],
        ];

        self::assertSame("\\:::\n\\[^1]: x\n", Writer::write($tree));
    }
}
