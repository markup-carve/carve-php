<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7078: lines below a moved or joined item and after a fence in a list, as djot.js 0.3.2 reads them; the
// regression rows match carve-php 0.2.0.
final class DjotMarkerSublist7078Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'fence after a nested list ends the list at an unindented line' => [
                "- - a\n\n    - d\n    ~~~\n      x\nx\n  1. n\n",
                "- - a\n    - d\n\n    ```\n      x\n    ```\n\nx\n1. n\n",
            ],
            'lazy line keeps a moved item open' => [
                "10. + a\n   2. m\n     ~~~\n x\n    2. m\n- n\n  + n\n",
                "{start=10}\n. - a\n\n  {start=2}\n  . m\n    ~~~\n    x\n    2. m\n\n- n\n  + n\n",
            ],
            'text past a joined item that opened its own list' => [
                "1. 1. a\n   > q\n 2. m\n     ***\n  1. n\n x\n  a) n\n",
                ". 1. a\n\n  > q\n\n  {start=2}\n  . m\n    \\***\n    1\\. n\n    x\n    a\\) n\n",
            ],
            'lines past a joined item after a description' => [
                "10. + a\n  : t\n     - d\n + n\n   ***\n  | a |\n",
                "{start=10}\n. - a\n\n  :: t\n     \\- d\n  : %%\n\n  - n\n    \\***\n    \\| a |\n",
            ],
            'lazy line before a blank keeps the moved list' => [
                "10. + a\n  a) n\n      ~~~\n x\nx\n\n  \tz\n",
                "{start=10}\n. - a\n\n  a) n\n     ~~~\n     x\n     x\n\n     z\n",
            ],
            'marker past a joined item after a break is text' => [
                "1) - a\n    x\n ***\n - d\n   + n\n    - d\n",
                "1) - a\n     x\n\n   ***\n\n   - d\n     + n\n     \\- d\n",
            ],
            'fence past a joined item is text' => [
                "1. 1. a\n  a) n\n 1. n\n   ~~~\n  \tz\n   - n\n",
                ". 1. a\n\n  a) n\n\n  . n\n    ~~~\n    z\n    \\- n\n",
            ],
            'lines past a moved description term' => [
                "1) - a\n  : t\n n\n    | a |\n   a) n\n",
                "1) - a\n\n   :: t\n      n\n      \\| a |\n      a\\) n\n   : %%\n",
            ],
            'fence after a nested list without a marker-line sublist' => [
                "- a\n\n  - d\n  ~~~\n  x\nx\n",
                "- a\n  - d\n\n  ```\n  x\n  ```\n\nx\n",
            ],
            '0.2.0 regression 1' => [
                "10. + a\n   - - a\n  - - z\n   1. # h\n",
                "{start=10}\n. - a\n\n\n\n  - - a\n  - - z\n\n  . = h\n",
            ],
            '0.2.0 regression 2' => [
                "10. + a\n    1) a\n   2. t\n       1) ~~~\n 2. d\n      10. x\n  # h\n",
                "{start=10}\n. - a\n\n  1) a\n\n  {start=2}\n  . t\n    1\\) ~~~\n  . d\n    10. x\n\n  = h\n",
            ],
            '0.2.0 regression 3' => [
                "10. + a\n   - m\n - - n\n  10. n\n      : a\n",
                "{start=10}\n. - a\n\n\n\n  - m\n  - - n\n\n  {start=10}\n  . n\n    : a\n",
            ],
            '0.2.0 regression 4' => [
                "10. + a\n10. n\n    1) t\n\n * - - -\n  - z\n    1. 1. > q\n       1. ::: w\n",
                "{start=10}\n. - a\n\n. n\n  1\\) t\n\n  ***\n\n  - z\n    1\\. 1\\. \\> q\n    1\\. \\::: w\n",
            ],
            '0.2.0 regression 5' => [
                "10. + a\n      1) n\n\n   + ```\n       a) - - -\n - z\n   - m\n",
                "{start=10}\n. - a\n    1\\) n\n\n  - ```\n      a) - - -\n    ```\n\n\n\n  - z\n    \\- m\n",
            ],
            '0.2.0 regression 6' => [
                "1. 1. a\n  : \n      1) - - -\n     - d\n t\n    : \n z\n",
                ". 1. a\n\n  :: %%\n  : 1) ***\n\n    - d\n      t\n\n    :: %%\n    : %%\n\n  z\n",
            ],
            '0.2.0 regression 7' => [
                "10. + a\n   1. 1. m\n 1. 1. # h\n  - - ***\n",
                "{start=10}\n. - a\n\n  . 1. m\n  . 1. = h\n\n  ***\n",
            ],
            '0.2.0 regression 8' => [
                "+ a) a\n\n a) ::: w\n    * x\n    - - n\n       2. ::: w\n 1) x\n",
                "- a) a\n\n  b) ::: w\n     - x\n\n\n\n     - - n\n         2. ::: w\n     :::\n  1) x\n",
            ],
            '0.2.0 regression 9' => [
                "10. + a\n\n   - x\n       t\n  + n\n  \t1. # h\n  - - - -\n 1) ~~~\n",
                "{start=10}\n. - a\n\n\n\n  - x\n    t\n\n\n\n  - n\n    1\\. \\# h\n\n  ***\n\n  1) ```\n     ```\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
