<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmTableEndsAndDelimitersReferenceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'block start ends the table (league/commonmark#1180): quote' => [
                "| a | b |\n| - | - |\n| 1 | 2 |\n> q | r\n",
                "|= a |= b |\n| 1 | 2 |\n\n> q | r\n",
            ],
            'block start ends the table (league/commonmark#1180): unordered list' => [
                "| a | b |\n| - | - |\n- l | m\n",
                "|= a |= b |\n\n- l | m\n",
            ],
            'block start ends the table (league/commonmark#1180): heading' => [
                "| a | b |\n| - | - |\n# h | x\n",
                "|= a |= b |\n\n= h | x\n",
            ],
            'block start ends the table (league/commonmark#1180): ordered list' => [
                "| a | b |\n| - | - |\n1. o | p\n",
                "|= a |= b |\n\n. o | p\n",
            ],
            'block start ends the table (league/commonmark#1180): fenced code' => [
                "| a | b |\n| - | - |\n```\nc\n```\n",
                "|= a |= b |\n\n```\nc\n```\n",
            ],
            'block start ends the table (league/commonmark#1180): thematic break' => [
                "| a | b |\n| - | - |\n***\n",
                "|= a |= b |\n\n***\n",
            ],
            'indented delimiter row (league/commonmark#1187): three spaces' => [
                "| a | b |\n   | - | - |\n",
                "|= a |= b |\n",
            ],
            'indented delimiter row (league/commonmark#1187): three-space header' => [
                "   | a | b |\n| - | - |\n",
                "|= a |= b |\n",
            ],
            'indented delimiter row (league/commonmark#1187): four-space header' => [
                "    | a | b |\n| - | - |\n",
                "```\n| a | b |\n```\n\n\\| - | - |\n",
            ],
            'not a delimiter row (pulldown-cmark#1191, #1194): spaced hyphens' => [
                "| a | b |\n|- -| - |\n",
                "\\| a | b |\n\\|- -| - |\n",
            ],
            'not a delimiter row (pulldown-cmark#1191, #1194): inner space' => [
                "| a |\n| -- - |\n",
                "\\| a |\n\\| -\\- - |\n",
            ],
            'not a delimiter row (pulldown-cmark#1191, #1194): space after colon' => [
                "| a | b |\n|: -| - |\n",
                "\\| a | b |\n\\|: -| - |\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testImport(string $src, string $out): void
    {
        self::assertSame($out, Carve::importDocument($src, ...Opts::import(['from' => 'gfm']))->source, $src);
    }
}
