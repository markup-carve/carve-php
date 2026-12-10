<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7086: list shapes under a marker-line sublist and lines between an item's column and its content column, as
// djot.js 0.3.2 reads them.
final class DjotListColumns7086Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'shape 1: fence on a nested marker line under a quote item' => [
                "- 1. a\n10. > q\n  - ```\n   - - t\n",
                "- . a\n\n{start=10}\n. > q\n\n  - ```\n    - - t\n    ```\n",
            ],
            'shape 2: lines past an item moved under a thematic-break item' => [
                "- - a\n a) > q\n 10. ***\n  a) a\n    + n\n",
                "- - a\n\n  a) > q\n\n  {start=10}\n  . ***\n\n    a) a\n       + n\n",
            ],
            'shape 3: sublist past a heading item moved under a break item' => [
                "1. 1. a\n2. ***\n - - # h\n    - - a\n\n",
                ". 1. a\n. ***\n\n  - - = h\n\n      - - a\n",
            ],
            'shape 4: code keeps columns past its fence column after an empty marker line' => [
                "- - a\n\n  a) m\n 1. \n  ~~~\n      * x\n    ~~~\n\n",
                "- - a\n\n  a) m\n\n  . ```\n        * x\n    ```\n",
            ],
            'block line between a plain item column and its content column' => [
                "1. > q\n  - ```\n   t\n",
                ". > q\n\n  - ```\n    t\n    ```\n",
            ],
            'item moved under a break item keeps its text' => [
                "10. ***\n a) a\n   + n\n",
                "{start=10}\n. ***\n\n  a) a\n     + n\n",
            ],
            'fence left of the content column after an empty marker line' => [
                " 1. \n  ~~~\n      y\n",
                ". ```\n      y\n  ```\n",
            ],
            'item moved left of a sublist keeps its own sublist' => [
                "2. x\n    1. 1. ***\n      1. m\n\n 1. 1. # h\n  a) n\n",
                "{start=2}\n. x\n  1\\. 1\\. \\***\n  1\\. m\n  . 1. = h\n\n    a) n\n",
            ],
            'item joining a deeper list ends where that list ends' => [
                "1. ::: w\n     2. a\n  1. z\n     - t\n",
                ". ::: w\n  {start=2}\n  . a\n  . z\n\n  - t\n  :::\n",
            ],
            'break and lazy line in the item paragraph stay text' => [
                "- a\n  ***\nm\n",
                "- a\n  \\***\n  m\n",
            ],
            'lazy line after a sublist fence closed by a paragraph' => [
                "- - ~~~\n  y\nx\n",
                "- - ```\n    ```\n\n  y\n  x\n",
            ],
            'unclosed fence in a nested item ends with the item, so the list is loose' => [
                "- a\n\n  - ```\n- t\n\n- u\n",
                "- a\n\n  - ```\n    ```\n\n- t\n\n- u\n",
            ],
            'thematic break past the content column opens no list' => [
                "10. x\n\n     - - -\n - d\n  + d\n",
                "{start=10}\n. x\n\n  ***\n\n  - d\n    + d\n",
            ],
            'break-shaped item joins the list past the content column' => [
                "1. \n     - x\n - - - - -\n    : x\n",
                ". - x\n  - ***\n\n  :: x\n  : %%\n",
            ],
            'fence-looking text in a paragraph opens no fence' => [
                "1) - a\n    - ~~~\n\n  - z\n",
                "1) - a\n     \\- ~~~\n\n   - z\n",
            ],
            'fence-looking lines past a moved item continue its paragraph' => [
                "1. > q\n - b\n  ```\n  x\n  ```\n",
                ". > q\n\n  - b\n    `\n    x\n    `\n",
            ],
            'whitespace-only code line keeps its columns past the fence' => [
                "- [ ] ```\n       a\n       \n       b\n  ```\n",
                "- [ ] ```\n       a\n       \n       b\n      ```\n",
            ],
            'whitespace-only code line under a moved fence' => [
                "- [ ] a\n      \n    10. x\n 10. ~~~\n       \n",
                "- [ ] a\n\n  {start=10}\n  . x\n  . ```\n      \n    ```\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
