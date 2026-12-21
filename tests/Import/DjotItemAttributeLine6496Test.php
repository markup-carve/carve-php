<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6496: an attribute line below item or description content is read as djot.js reads it: paragraph text
// when it continues the paragraph, otherwise a block attribute group (carve-js main output).
final class DjotItemAttributeLine6496Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{string, int|null, string}>}>
     */
    public static function provider(): array
    {
        return [
            'attribute line below item content' => [
                "- item\n  {.a}\n",
                "- item\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'attribute line below description content' => [
                ": term\n\n  para\n  {.a}\n",
                ":: term\n: para\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'group inside a div that opens an item' => [
                "- ::: w\n  {k=v}\n\n  :::\n",
                "- ::: w\n\n  :::\n",
                [
                    ['import-attribute-dropped', 2, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'two groups in an item' => [
                "- {.a}\n  {.b}\n\nx\n",
                "- %%\n\nx\n",
                [
                    ['import-attribute-dropped', 1, 'Block attributes have no following block in their container; dropped.'],
                    ['import-attribute-dropped', 2, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'invalid group in a description' => [
                ": term\n\n  {.é}\n",
                ":: term\n: \\{.é}\n",
                [],
            ],
            'attribute line between item lines' => [
                "- l\n  {.a}\n  para\n",
                "- l\n  para\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'attribute line below a sibling item' => [
                "- a\n- b\n  {.a}\n",
                "- a\n- b\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'attribute line one column in' => [
                "- li\n {.a}\n",
                "- li\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'attribute line below a quote in an item' => [
                "- > q\n  {.a}\n",
                "- > q\n",
                [
                    ['import-attribute-dropped', 2, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line in an ordered item' => [
                "1. one\n   {.a}\n",
                ". one\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'two attribute lines below item content' => [
                "- item\n  {.a}\n  {.b}\n",
                "- item\n",
                [
                    ['import-whitespace-normalized', null, 'Djot extra soft break removed'],
                ],
            ],
            'attribute line in a nested item' => [
                "- - li\n   {k=v}\n",
                "- - li\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
                ],
            ],
            'attribute line in a list in a quote' => [
                "> - item\n>   {.a}\n",
                "> - item\n",
                [
                    ['import-whitespace-normalized', null, 'Djot trailing soft break removed'],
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
