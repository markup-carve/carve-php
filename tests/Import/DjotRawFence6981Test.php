<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6981: a raw fence strips indentation up to its source column, as djot.js reads it.
 */
final class DjotRawFence6981Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'raw on a footnote marker line' => [
                "x[^a]\n\n[^a]: ``` =latex\n  x\n\n   y\n  ```\n",
                "x[^a]\n\n[^a]: ```=latex\n  x\n\n  y\n  ```\n",
            ],
            'tilde raw on a footnote marker line' => [
                "x[^a]\n\n[^a]: ~~~ =latex\n  x\n\n   y\n  ~~~\n",
                "x[^a]\n\n[^a]: ```=latex\n  x\n\n  y\n  ```\n",
            ],
            'raw past extra list marker spaces' => [
                "-   ``` =html\n    x\n     y\n    ```\n",
                "- ```=html\n  x\n   y\n  ```\n",
            ],
            'raw behind a task box keeps deeper lines' => [
                "- [ ] ``` =html\n      x\n\n       y\n      ```\n",
                "- [ ] ```=html\n      x\n\n       y\n      ```\n",
            ],
        ];
    }

    #[DataProvider('examples')]
    public function testFenceReadsLikeDjotJs(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
    }
}
