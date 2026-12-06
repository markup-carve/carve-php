<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotNestedItemOwnership7507Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'heading and fence' => [
                "- - a\n  - # h\n    ```\n    x\n    ```\n  text\n",
                "- - a\n  - = h\n\n    ```\n    x\n    ```\n\n  text\n",
            ],
            'following outer item' => [
                "- - a\n  - # h\n    ```\n    x\n    ```\n  text\n- b\n",
                "- - a\n  - = h\n\n    ```\n    x\n    ```\n\n  text\n- b\n",
            ],
            'fence without heading' => [
                "- - a\n  - ```\n    x\n    ```\n  text\n",
                "- - a\n  - ```\n    x\n    ```\n\n  text\n",
            ],
            'quoted list' => [
                "> - - a\n>   - # h\n>     ```\n>     x\n>     ```\n>   text\n",
                "> - - a\n>   - = h\n>\n>     ```\n>     x\n>     ```\n>\n>   text\n",
            ],
            'nested sibling remains nested' => [
                "- - a\n  - # h\n    ```\n    x\n    ```\n  - ```\n    z\n    ```\n    inner\n",
                "- - a\n  - = h\n\n    ```\n    x\n    ```\n  - ```\n    z\n    ```\n\n    inner\n",
            ],
            'loose boundary after moved paragraph' => [
                "- - a\n  - # h\n    ```\n    x\n    ```\n  text\n\n- next\n",
                "- - a\n  - = h\n\n    ```\n    x\n    ```\n\n  text\n\n- next\n",
            ],
            'nested marker fence keeps inner paragraph' => [
                "- - a\n  - ```\n    ```\n    inner\n    ```\n  text\n",
                "- - a\n  - ```\n    ```\n\n    inner\n    `\n    text`\n",
            ],
        ];
    }

    #[DataProvider('examples')]
    public function testOuterColumnParagraphAfterNestedFence(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
