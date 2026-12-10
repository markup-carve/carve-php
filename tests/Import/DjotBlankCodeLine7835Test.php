<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7835: a white-space-only code line keeps its spaces past the fence column, as djot.js 0.3.2 reads it.
final class DjotBlankCodeLine7835Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'marker-line sublist' => [
                "- - x\n\n    ```\n     \n    ```\n",
                "- - x\n\n    ```\n     \n    ```\n",
            ],
            'deeper marker-line sublist' => [
                "- - - x\n\n      ```\n         \n      ```\n",
                "- - - x\n\n      ```\n         \n      ```\n",
            ],
            'indented fence in the sublist' => [
                "1. - x\n\n      ```\n          \n      ```\n",
                ". - x\n\n    ```\n        \n    ```\n",
            ],
            'quoted marker-line sublist' => [
                "> - - x\n>\n>     ```\n>        \n>     ```\n",
                "> - - x\n>\n>     ```\n>        \n>     ```\n",
            ],
            'footnote' => [
                "a[^n]\n\n[^n]: x\n\n  ```\n     \n  ```\n",
                "a[^n]\n\n[^n]: x\n\n  ```\n     \n  ```\n",
            ],
            'spaces up to the fence column' => [
                "- - x\n\n    ```\n    \n    ```\n",
                "- - x\n\n    ```\n\n    ```\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testKeepsTheSpacesPastTheFenceColumn(string $input, string $expected): void
    {
        self::assertSame($expected, self::imported($input));
        self::assertSame($expected, self::imported(str_replace("\n", "\r\n", $input)));
    }

    private static function imported(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
    }
}
