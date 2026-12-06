<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ListTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 tests/TestCase/Converter/ATableWhoseCellsHoldBlocksImportsAsAListTableTest.php: Markdown export writes
 * a list table as its pipe table (markup-carve/carve#7163, carve#2392, carve-js#5829).
 */
final class ListTableMarkdown7163Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function tables(): array
    {
        return [
            'alignment and headers' => [
                "{aligns=\"right\" header-cols=1}\n::: list-table\n- - a\n  -{header} b\n:::",
                "| a | b |\n| ---: | --- |\n",
            ],
            'group label and caption' => [
                "::: list-table \"Caption\" [group]\n- - A\n  - B\n:::",
                "**group**\n\n|  |  |\n| --- | --- |\n| A | B |\n\nCaption\n",
            ],
            'block cell' => [
                "::: list-table\n- - a\n  - > block\n  - b\n:::",
                "|  |  |  |\n| --- | --- | --- |\n| a | block | b |\n",
            ],
            'nested list' => ["::: list-table\n- - a\n    - nested\n:::\n", "|  |\n| --- |\n| a nested |\n"],
            'nested code' => ["::: list-table\n- - a\n    ```\n    code\n    ```\n:::\n", "|  |\n| --- |\n| a code |\n"],
            'not a grid' => ["::: list-table \"T\"\n- one\n- two\n:::\n", "**T**\n\n- one\n- two\n"],
        ];
    }

    #[DataProvider('tables')]
    public function testAListTableIsWrittenAsAPipeTable(string $source, string $markdown): void
    {
        self::assertSame($markdown, Carve::writeTo('markdown', Carve::parse($source, Opts::of(['extensions' => [ListTable::bundle()]]))));
    }
}
