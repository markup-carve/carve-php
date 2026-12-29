<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-018: the report on whitespace removed at the edge of a block names the text or break that the edge ends in.
 */
final class WhitespaceEdgeOwnerTest extends TestCase
{
    /**
     * @param string $html
     * @param string $source
     * @param array<array{int, int}> $ranges The start and end of each report on removed whitespace.
     */
    #[DataProvider('edges')]
    public function testNamesTheNodeAtTheEdge(string $html, string $source, array $ranges): void
    {
        $result = Carve::importDocument($html);
        $found = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'import-whitespace-normalized') {
                $found[] = [$entry->range?->startOffset, $entry->range?->endOffset];
            }
        }

        self::assertSame($source, $result->source);
        self::assertSame($ranges, $found);
    }

    /**
     * @return array<string, array{string, string, array<array{int, int}>}>
     */
    public static function edges(): array
    {
        return [
            'before a nested list' => [
                "<ul>\n<li>a\n  <ul><li>b</li></ul>\n</li>\n</ul>",
                "- a\n  - b\n",
                [[9, 13], [9, 13]],
            ],
            'behind a pair' => [
                "<ul><li>a <strong>b</strong>\n  <ul><li>c</li></ul></li></ul>",
                "- a *b*\n  - c\n",
                [[28, 31], [28, 31]],
            ],
            'behind a line break' => [
                "<ul><li>a <br>\n  <ul><li>c</li></ul></li></ul>",
                "- a\n  - c\n",
                [[14, 17], [10, 14]],
            ],
            'behind a comment' => [
                "<ul><li>a\n<!-- c -->\n<ul><li>c</li></ul></li></ul>",
                "- a\n  - c\n",
                [[20, 21], [8, 10]],
            ],
            'behind the text of a refused image' => [
                "<ul><li>a <img src=\"javascript:x\" alt=\"b\n\">\n<ul><li>c</li></ul></li></ul>",
                "- a b\n  - c\n",
                [[43, 44], [10, 43]],
            ],
            'around a pair' => [
                "<ul><li><p>x</p>\n <em>a</em> <ul><li>c</li></ul></li></ul>",
                "- x\n\n  /a/\n\n  - c\n",
                [[16, 18], [16, 18]],
            ],
            'before a line break' => [
                "<ul><li><p>x</p>\n<br>a<ul><li>c</li></ul></li></ul>",
                "- x\n\n  \\\n  a\n\n  - c\n",
                [[16, 17]],
            ],
            'before an empty pair' => [
                "<ul><li><p>x</p>\n<strong></strong>a<ul><li>c</li></ul></li></ul>",
                "- x\n\n  a\n\n  - c\n",
                [[16, 17]],
            ],
            'at the start of a paragraph' => [
                "<p> \n<b>a</b></p>",
                "*a*\n",
                [[3, 5], [3, 5]],
            ],
            'behind a span' => [
                "<p>a\n<span>b </span>\n </p>",
                "a\n[b ]{}\n",
                [[20, 22], [20, 22]],
            ],
            'behind a span that ends in a break' => [
                "<p>a\n<span>b<br></span>\n </p>",
                "a\n[b\\\n]{}\n",
                [[23, 25], [23, 25]],
            ],
        ];
    }
}
