<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListSpacingPort7475Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djot(): array
    {
        return [
            'carve#7475' => ["- - ***\n\n    - li\n\n- - n\n", "***\n\n- li\n- - n\n"],
            'carve#7602' => ["- a\n\n- - s\n", "- a\n- - s\n"],
            'indented first item' => ["  - li\n\n- - n\n", "- li\n- - n\n"],
            'indented first item, later sibling' => [" - li\n\n- * n\n\n- z\n", "- li\n- - n\n- z\n"],
            'indented first item, paragraph sibling stays loose' => ["  - li\n\n- n\n", "- li\n\n- n\n"],
            'thematic break item is not a nested list' => ["+ - ***\n\n+ li\n+ - n\n", "- ***\n\n- li\n\n- - n\n"],
        ];
    }

    #[DataProvider('djot')]
    public function testDjotListSpacing(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function gfm(): array
    {
        return [
            'carve#7548' => ["- <!-- c -->\n  y\n- z\n", "- %% c\n\n  y\n- z\n"],
            'comment alone in the item' => ["- <!-- c -->\n- z\n", "- %% c\n- z\n"],
            'carve-js#6397: a single item splits the comment off too' => ["- <!-- c -->\n  y\n", "- %% c\n\n  y\n"],
            'ordered list' => ["1. <!-- c -->\n   y\n2. z\n", ". %% c\n\n  y\n. z\n"],
            'comment run' => ["- <!-- c -->\n  <!-- d -->\n  y\n- z\n", "- %% c\n  %% d\n\n  y\n- z\n"],
            'comment run alone' => ["- <!-- c -->\n  <!-- d -->\n- z\n", "- %% c\n  %% d\n- z\n"],
        ];
    }

    #[DataProvider('gfm')]
    public function testGfmLeadingItemComment(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
