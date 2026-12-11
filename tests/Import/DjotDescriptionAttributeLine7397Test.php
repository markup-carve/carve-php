<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7397: an attribute line that ends a Djot description is read as djot.js reads it, never as attributes of the
// description (carve-js main output).
final class DjotDescriptionAttributeLine7397Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{string, int|null, string}>}>
     */
    public static function provider(): array
    {
        return [
            'attribute line below a list in a description' => [
                ":\n  - l\n  {.a}\n: t\n",
                ":: %%\n: - l\n:: t\n: %%\n",
                [
                    ['import-attribute-dropped', 3, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line below a table in a description' => [
                ":\n  | c |\n\n  {.a}\n: t\n",
                ":: %%\n: | c |\n:: t\n: %%\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line right below a table in a description' => [
                ": x\n\n  | c |\n  {.a}\n: t\n",
                ":: x\n: | c |\n:: t\n: %%\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'attribute line below a quote in a description' => [
                ": x\n\n  > q\n  {.a}\n",
                ":: x\n: > q\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                ],
            ],
            'two attribute lines end a description' => [
                ": x\n\n  - l\n  {.a}\n  {.b}\n: t\n",
                ":: x\n: - l\n:: t\n: %%\n",
                [
                    ['import-attribute-dropped', 4, 'Block attributes have no following block in their container; dropped.'],
                    ['import-attribute-dropped', 5, 'Block attributes have no following block in their container; dropped.'],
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
