<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GFM comment runs in list items (carve-php#7047, carve-js#6397, carve#7822).
 */
final class GfmCommentRuns7047Test extends TestCase
{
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
