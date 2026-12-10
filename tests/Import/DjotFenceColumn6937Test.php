<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6937: a code line loses its indentation up to the source column of the fence, as djot.js 0.3.2 reads it.
final class DjotFenceColumn6937Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'task item' => [
                "* [ ] ```\n      a\n  ```\n",
                "- [ ] ```\n  a\n  ```\n",
            ],
            'task item, deeper line' => [
                "* [ ] ```\n        a\n  ```\n",
                "- [ ] ```\n        a\n      ```\n",
            ],
            'task item, line short of the fence column' => [
                "* [ ] ```\n    a\n  ```\n",
                "- [ ] ```\n  a\n  ```\n",
            ],
            'checked task with a wide gap' => [
                "- [x]  ```\n       a\n  ```\n",
                "- [x] ```\n  a\n  ```\n",
            ],
            'extra marker spaces' => [
                "*   ```\n     a\n  ```\n",
                "- ```\n   a\n  ```\n",
            ],
            'task item in a quote' => [
                "> * [ ] ```\n>       a\n>   ```\n",
                "> - [ ] ```\n>   a\n>   ```\n",
            ],
            'fence below the marker line keeps its spaces' => [
                "* [ ] x\n\n  ```\n    a\n  ```\n",
                "- [ ] x\n\n  ```\n    a\n  ```\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testStripsUpToTheFenceColumn(string $input, string $expected): void
    {
        self::assertSame($expected, self::imported($input));
        self::assertSame($expected, self::imported(str_replace("\n", "\r\n", $input)));
    }

    private static function imported(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
    }
}
