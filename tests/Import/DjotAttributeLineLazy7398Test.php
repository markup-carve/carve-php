<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7398: an attribute line below the marker column of the item that opened the paragraph opens a block in
// djot.js, so an unindented line below it is no lazy text (carve-js main output).
final class DjotAttributeLineLazy7398Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{string, int|null, string}>}>
     */
    public static function provider(): array
    {
        return [
            'column-0 paragraph after an attribute line in a description' => [
                ": t\n\n  - li\n  {k=v}\n\$\$\nm\n\$\$\n",
                ":: t\n: - li\n\n\$\$\nm\n\$\$\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'the same in a quote' => [
                "> : t\n>\n>   - li\n>   {k=v}\n> \$\$\n> m\n> \$\$\n",
                "> :: t\n> : - li\n>\n> \$\$\n> m\n> \$\$\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line inside the item stays text' => [
                ": t\n\n  - li\n   {k=v}\n\$\$\n",
                ":: t\n: - li\n    \$\$\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'column-0 paragraph after an attribute line in a nested item' => [
                "- - li\n  {k=v}\n\$\$\n",
                "- - li\n\n\$\$\n",
                [
                    ['import-attribute-dropped', 2, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'column-0 sibling item after an attribute line' => [
                "- - li\n  {k=v}\n- b\n",
                "- - li\n- b\n",
                [
                    ['import-attribute-dropped', 2, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line in a sibling after a quote item' => [
                "- > q\n- b\n {.a}\nx\n",
                "- > q\n- b\n  x\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'attribute line in an ordered sibling after a quote item' => [
                "1. > q\n2. b\n   {.a}\nx\n",
                ". > q\n. b\n  x\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'block attribute line in a sibling after a quote item' => [
                "- > q\n- - b\n  {.a}\nx\n",
                "- > q\n- - b\n\nx\n",
                [
                    ['import-attribute-dropped', 3, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line one column in, in a div in an item' => [
                "- ::: w\n  a\n {.a}\nx\n",
                "- ::: w\n  a\n  x\n  :::\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'attribute line in a div in an item' => [
                "- ::: w\n  a\n  {.a}\nx\n",
                "- ::: w\n  a\n  x\n  :::\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'attribute line after a closed div in an item' => [
                "- ::: w\n  a\n  :::\n  {.a}\nx\n",
                "- ::: w\n  a\n  :::\n\nx\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line after a code block in an item' => [
                "- ```\n  c\n  ```\n  {.a}\nx\n",
                "- ```\n  c\n  ```\n\nx\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line in a description below a nested list, then a heading' => [
                ": a\n\n  - b\n  {.a}\n# h\n",
                ":: a\n: - b\n\n= h\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
        ];
    }

    /**
     * @param string $djot
     * @param string $expected
     * @param array<array{string, int|null, string}> $diagnostics
     */
    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected, array $diagnostics): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $actual = array_map(
            static fn ($entry): array => [$entry->code->value, $entry->sourceLine, $entry->message],
            $result->diagnostics,
        );
        $this->assertSame($diagnostics, $actual);
    }
}
