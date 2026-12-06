<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ListTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js test/list-table-markdown-7167.test.ts (markup-carve/carve#7167, carve-js#5943): the 0.1.18
 * ATableWhoseCellsHoldBlocksImportsAsAListTableTest shapes, as 0.1.17 wrote them.
 */
final class ListTableMarkdown7167Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function tables(): array
    {
        return [
            'escaped caret' => [
                "{header-rows=1}\n::: list-table \"Steps\"\n- - Step\n  - Detail\n- -{header} 1\n\n  - Install.\n\n"
                . "    ```\n    npm i\n    ```\n- - \\^\n  - <\n:::\n",
                "| Step | Detail |\n| --- | --- |\n| 1 | Install. npm i |\n| ^ |  |\n\nSteps\n",
            ],
            'every row list' => [
                "::: list-table [Lbl]\n- - a\n  - b\n\n  1. c\n  2. d\n:::\n",
                "**Lbl**\n\n|  |  |  |  |\n| --- | --- | --- | --- |\n| a | b | c | d |\n",
            ],
            'trailing block' => ["::: list-table\n- - a\n  - b\n\n  tail\n:::\n", "|  |  |\n| --- | --- |\n| a | b tail |\n"],
            'code block end' => [
                "::: list-table\n- - a\n\n    ```\n    x\n\n      y\n    ```\n\n  tail\n:::\n",
                "|  |\n| --- |\n| a x    y tail |\n",
            ],
            'paragraph row' => ["::: list-table\n- a\n:::\n", "- a\n"],
        ];
    }

    #[DataProvider('tables')]
    public function testWithTheExtension(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source, Opts::of(['extensions' => [ListTable::bundle()]]))));
    }

    public function testWithoutTheExtension(): void
    {
        self::assertSame(
            "|  |  |\n| --- | --- |\n| a | b |\n",
            Carve::writeTo('markdown', Carve::parse("::: list-table\n- - a\n  - b\n:::\n")),
        );
    }
}
