<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Djot list ownership as djot.js 0.3.2 reads it (carve-php#6866, #6877, carve#7816, carve#7836) and GFM comment runs in list items
 * (carve-js#6397, carve#7822).
 */
final class ListOwnership6866Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djot(): array
    {
        return [
            'carve-php#6866' => ["1. - ***\n\n   1. li\n  - n\n", ". ***\n\n  . li\n\n  - n\n"],
            'thematic break item, list below it' => ["1. - ***\n  - n\n", ". ***\n\n  - n\n"],
            'spaced thematic break item' => ["1. - - -\n\n   1. li\n  - n\n", ". ***\n\n  . li\n\n  - n\n"],
            'thematic break on a later item' => ["- x\n- - ***\n  - n\n", "- x\n- ***\n\n  - n\n"],
            'thematic break sibling stays an item' => ["- a\n- ***\n", "- a\n- ***\n"],
            'carve#7816' => ["  - li\n- * n\n  * o\n", "- li\n- - n\n\n\n\n- o\n"],
            'carve#7816 after a blank' => ["  - li\n- * n\n\n  * o\n", "- li\n- - n\n\n\n\n- o\n"],
            'carve#7816 deeper first item' => ["   - li\n- * n\n  * o\n", "- li\n- - n\n\n\n\n- o\n"],
            'paragraph at the first column after a blank leaves the list' => ["  - li\n- n\n\n  x\n", "- li\n- n\n\nx\n"],
            'quote at the first column leaves the list' => ["  - li\n- n\n  > q\n", "- li\n- n\n\n> q\n"],
            'lazy line at the first column stays' => ["  - li\n- n\n  x\n", "- li\n- n\n  x\n"],
            'line past the first column stays in the item' => ["  - li\n- * n\n   * o\n", "- li\n- - n\n    \\* o\n"],
            'tab-indented item after a less indented sibling stays nested' => [
                "  - li\n- * n\n\n\t- y\n",
                "- li\n- - n\n\n\n\n  - y\n",
            ],
            'tab-indented first item takes a line at two spaces' => ["\t- li\n- * n\n  * o\n", "- li\n- - n\n  - o\n"],
            'carve#7836 tab counts one column' => [" - li\n- n\n\n\tx\n", "- li\n- n\n\nx\n"],
            'carve#7836 space at the first column' => [" - li\n- n\n\n x\n", "- li\n- n\n\nx\n"],
            'carve#7836 tab after a space stays in the item' => [" - li\n- n\n\n \tx\n", "- li\n\n- n\n\n  x\n"],
            'carve-php#6877' => ["1. - x\n\n   1. li\n  - n\n", ". - x\n\n  . li\n\n  - n\n"],
            'carve-php#6877 quote' => ["1. - x\n\n   1. li\n  > q\n", ". - x\n\n  . li\n\n  > q\n"],
            'carve-php#6877 wide marker' => ["10. - x\n\n    1. li\n  - n\n", "{start=10}\n. - x\n\n  . li\n\n  - n\n"],
            'carve-php#6877 fence keeps its content columns' => ["1. - x\n ```\n  c\n ```\n", ". - x\n\n  ```\n   c\n  ```\n"],
            'carve-php#6877 fence after the sublist' => [
                "1. - x\n\n   1. li\n  ```\n   c\n  ```\n",
                ". - x\n\n  . li\n\n  ```\n   c\n  ```\n",
            ],
        ];
    }

    #[DataProvider('djot')]
    public function testDjot(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function gfm(): array
    {
        return [
            'carve-js#6397' => ["- <!-- x -->\n  b\n", "- %% x\n\n  b\n"],
            'carve#7822' => [
                "- <pre>p</pre>\n  <!-- c -->\n  <!-- d -->\n  y\n- z\n",
                "- ```=html\n  <pre>p</pre>\n  ```\n  %% c\n  %% d\n\n  y\n- z\n",
            ],
            'carve#7822 run ends the item' => [
                "- <span>s</span>\n  <!-- c --> y\n  <!-- c -->\n  <!-- d -->\n",
                "- `<span>`{=html}s`</span>`{=html}\n\n  ```=html\n  <!-- c --> y\n  ```\n  %% c\n  %% d\n",
            ],
        ];
    }

    #[DataProvider('gfm')]
    public function testGfm(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
