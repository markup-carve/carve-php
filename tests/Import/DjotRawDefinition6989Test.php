<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6989: a definition after an unclosed raw fence on a definition marker line continues the same list, as
 * djot.js reads it.
 */
final class DjotRawDefinition6989Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'next definition after a blank line' => [
                ": ``` =html\n  x\n\n: z\n",
                ":: %%\n: ```=html\n  x\n\n  ```\n:: z\n: %%\n",
            ],
            'tilde fence and two blank lines' => [
                ": ~~~ =html\n  x\n\n\n: z\n",
                ":: %%\n: ```=html\n  x\n\n\n  ```\n:: z\n: %%\n",
            ],
            'next definition right below' => [
                ": ``` =html\n  x\n: z\n",
                ":: %%\n: ```=html\n  x\n  ```\n:: z\n: %%\n",
            ],
            'inside a list item' => [
                "- : ``` =html\n    x\n\n  : z\n",
                "- :: %%\n  : ```=html\n    x\n\n    ```\n  :: z\n  : %%\n",
            ],
            'inside a block quote' => [
                "> : ``` =html\n>   x\n>\n> : z\n",
                "> :: %%\n> : ```=html\n>   x\n>\n>   ```\n> :: z\n> : %%\n",
            ],
            'a paragraph after the fence stays apart' => [
                ": ``` =html\n  x\n\nz\n",
                ":: %%\n: ```=html\n  x\n\n  ```\n\nz\n",
            ],
        ];
    }

    #[DataProvider('examples')]
    public function testDefinitionContinuesTheList(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
    }
}
