<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7060-7063: lines around a sublist opened on an item's marker line, as djot.js 0.3.2 reads them.
final class DjotMarkerSublist7060Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            '7060 deeper marker under a joined item' => [
                "1. - a\n  - d\n   - n\n",
                ". - a\n  - d\n    \\- n\n",
            ],
            '7060 bullet item, lazy line between' => [
                "- - a\n - n\n c\n  - d\n",
                "- - a\n  - n\n    c\n    \\- d\n",
            ],
            '7060 after a blank the marker opens a list in the joined item' => [
                "- - a\n\n - n\n\n  - d\n",
                "- - a\n\n  - n\n\n    - d\n",
            ],
            '7060 a marker at the joined item stays a sibling' => [
                "- - a\n - n\n - d\n",
                "- - a\n  - n\n  - d\n",
            ],
            '7061 blank line in a moved fence' => [
                "- - a\n     - d\n ~~~\n\n   x\n",
                "- - a\n    \\- d\n\n  ```\n\n    x\n  ```\n",
            ],
            '7061 blank line in a fence at the sublist column' => [
                "- - a\n     - d\n  ~~~\n\n    x\n",
                "- - a\n    \\- d\n\n  ```\n\n    x\n  ```\n",
            ],
            '7061 raw block' => [
                "- - a\n     - d\n ``` =html\n\n   x\n",
                "- - a\n    \\- d\n\n  ```=html\n\n    x\n  ```\n",
            ],
            '7062 unclosed fence in a description' => [
                ": - a\n ~~~\nn\n",
                ":: %%\n: - a\n\n  ```\n  ```\n\nn\n",
            ],
            '7062 unclosed fence after a lazy marker line' => [
                "1. 1. a\n      - n\n   ```\nn\n",
                ". 1. a\n     \\- n\n\n  ```\n  ```\n\nn\n",
            ],
            '7062 closed fence leaves no paragraph' => [
                ": - a\n  ~~~\n  x\n  ~~~\nn\n",
                ":: %%\n: - a\n\n  ```\n  x\n  ```\n\nn\n",
            ],
            '7063 thematic break in a description' => [
                ": - a\n  ***\nn\n",
                ":: %%\n: - a\n\n  ***\n\nn\n",
            ],
            '7062 fence after a paragraph past the break is text' => [
                ": - a\n  ***\n  x\n  ~~~\nd\n",
                ":: %%\n: - a\n\n  ***\n\n  x\n  ~~~\n  d\n",
            ],
            '7062 break inside a moved item that opened its own list is text' => [
                "- * a\n - n\n  ***\nd\n",
                "- - a\n\n\n\n  - n\n    \\***\n    d\n",
            ],
            '7062 line after a bare sublist marker opens a paragraph' => [
                "- -\n z\n  ***\nn\n",
                "- - %%\n\n  z\n  \\***\n  n\n",
            ],
            '7062 fence at the list column after a joined item' => [
                "1) - a\n \tz\n  - d\n   ```\n      x\n      ```\nn\n",
                "1) - a\n     z\n   - d\n\n   ```\n      x\n   ```\n\nn\n",
            ],
            'moved fence keeps a line left of its column' => [
                "10. + a\n\n   2. m\n  n\n   ~~~\n - n\n      2. m\n",
                "{start=10}\n. - a\n\n  {start=2}\n  . m\n    n\n\n  ```\n  - n\n     2. m\n  ```\n",
            ],
            'moved fence after a joined item keeps a line left of its column' => [
                "1) - a\n\n  - n\n  ~~~\n     1. n\n    a) n\n : t\n",
                "1) - a\n\n   - n\n\n   ```\n      1. n\n     a) n\n   : t\n   ```\n",
            ],
            '7063 paragraph after the break takes a lazy line' => [
                ": - a\n  ***\n  b\nn\n",
                ":: %%\n: - a\n\n  ***\n\n  b\n  n\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testImport(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
