<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6981 and #6982: a fenced block strips indentation up to its fence's source column, and an unclosed one
 * keeps the blank lines its container owns, as djot.js reads them.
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
            'unclosed raw at the end of a list item' => [
                "- x\n\n  ``` =html\n  <b>\n\nafter\n",
                "- x\n\n  ```=html\n  <b>\n\n  ```\n\nafter\n",
            ],
            'unclosed raw keeps every owned blank line' => [
                "- x\n\n  ``` =html\n  <b>\n\n\nafter\n",
                "- x\n\n  ```=html\n  <b>\n\n\n  ```\n\nafter\n",
            ],
            'unclosed raw at the end of a footnote' => [
                "x[^a]\n\n[^a]: ``` =html\n  <b>\n\nafter\n",
                "x[^a]\n\n[^a]: ```=html\n  <b>\n\n  ```\n\nafter\n",
            ],
            'unclosed raw at the end of the document' => [
                "- x\n\n  ``` =html\n  <b>\n\n",
                "- x\n\n  ```=html\n  <b>\n\n  ```\n",
            ],
            'unclosed raw keeps quoted blank lines only' => [
                "> - x\n>\n>   ``` =html\n>   <b>\n>\n\nafter\n",
                "> - x\n>\n>   ```=html\n>   <b>\n>\n>   ```\n\nafter\n",
            ],
            'unclosed code at the end of a list item' => [
                "- x\n\n  ``` php\n  <b>\n\nafter\n",
                "- x\n\n  ```php\n  <b>\n\n  ```\n\nafter\n",
            ],
            'closed raw drops the blank line after it' => [
                "- x\n\n  ``` =html\n  <b>\n  ```\n\nafter\n",
                "- x\n\n  ```=html\n  <b>\n  ```\n\nafter\n",
            ],
            'unclosed code keeps a white space line past the fence column' => [
                "- x\n\n  ```\n  a\n     \nnext\n",
                "- x\n\n  ```\n  a\n     \n  ```\n\nnext\n",
            ],
            'unclosed raw keeps a quoted tab line' => [
                "> - x\n>\n>   ``` =html\n>   a\n>   \t\nnext\n",
                "> - x\n>\n>   ```=html\n>   a\n>   \t\n>   ```\n\nnext\n",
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
