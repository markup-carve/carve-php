<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7032: a line moved to the column of a sublist opened on an item's marker line keeps the lines under it
// relative when it opens a list of its own, as djot.js 0.3.2 reads them.
final class DjotSublistColumns7032Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'bullet item, ordered line' => [
                "- - a\n\n 1. n\n\n  c\n",
                "- - a\n\n  . n\n\n    c\n",
            ],
            'description marker' => [
                ": - a\n\n 1. n\n\n  c\n",
                ":: %%\n: - a\n\n  . n\n\n    c\n",
            ],
            'ordered outer item' => [
                "1. - a\n\n  1. n\n\n   c\n",
                ". - a\n\n  . n\n\n    c\n",
            ],
            'lazy line under the moved item' => [
                "- - a\n\n 1. n\n  - d\n",
                "- - a\n\n  . n\n    \\- d\n",
            ],
            'item joining the sublist takes its column' => [
                "- - a\n\n - n\n\n  c\n",
                "- - a\n\n  - n\n\n  c\n",
            ],
            'item joining a list opened at the sublist column' => [
                "* a) a\n  1. n\n    n\n 2. m\n  + n\n",
                "- a) a\n\n  . n\n    n\n  . m\n\n  - n\n",
            ],
            'ambiguous roman sublist joined by an alphabetic item' => [
                "- i. a\n\n a. b\n\n  c\n",
                "- {start=9}\n  a. a\n\n  b. b\n\n  c\n",
            ],
            'alphabetic sublist joined by an ambiguous item' => [
                "- a. a\n\n i. b\n\n  c\n",
                "- a. a\n\n  b. b\n\n  c\n",
            ],
            'unclosed fence ends with its item' => [
                "10. + a\n  1. n\n\n     ```\n     n\n 1. n\n",
                "{start=10}\n. - a\n\n  . n\n\n    ```\n    n\n    ```\n\n  . n\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testImport(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
