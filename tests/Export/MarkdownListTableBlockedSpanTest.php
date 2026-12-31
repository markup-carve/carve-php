<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A list-table span mark that joins nothing is an ordinary cell that holds the mark as text (C2-X-076).
 */
final class MarkdownListTableBlockedSpanTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null, string, array<string>}>
     */
    public static function tables(): array
    {
        $span = 'table-span-flattened';
        $demoted = 'table-header-row-demoted';

        return [
            'a mark below the head' => [
                "{header-rows=1}\n::: list-table\n- - a\n- - ^\n:::\n",
                "|= a |\n| ^ |\n",
                "| a |\n| --- |\n| ^ |\n",
                [],
            ],
            'a mark below the head in a header column' => [
                "{header-rows=1 header-cols=1}\n::: list-table\n- - a\n- - ^\n:::\n",
                null,
                "| a |\n| --- |\n| ^ |\n",
                [$demoted],
            ],
            'a mark in the first row and column' => [
                "{header-rows=1}\n::: list-table\n- - ^\n  - <\n- - <\n  - b\n:::\n",
                "|= ^ |= < |\n| < | b |\n",
                "| ^ |  |\n| --- | --- |\n| < | b |\n",
                [$span],
            ],
            'a mark in the first row of the foot' => [
                "{footer-rows=1}\n::: list-table\n- - a\n- - ^\n:::\n",
                null,
                "|  |\n| --- |\n| a |\n| ^ |\n",
                [],
            ],
            'a foot whose attribute has capital letters' => [
                "{Footer-Rows=1}\n::: list-table\n- - a\n- - ^\n:::\n",
                null,
                "|  |\n| --- |\n| a |\n| ^ |\n",
                [],
            ],
            'a mark below a wide cell' => [
                "::: list-table\n- - a\n  - <\n- - ^\n  - ^\n:::\n",
                "| a | < |\n| ^ | ^ |\n",
                "|  |  |\n| --- | --- |\n| a |  |\n| ^ | ^ |\n",
                [$span],
            ],
            'a column mark beside a row span' => [
                "::: list-table\n- - a\n  - b\n- - ^\n  - <\n:::\n",
                "| a | b |\n| ^ | < |\n",
                "|  |  |\n| --- | --- |\n| a | b |\n|  | < |\n",
                [$span],
            ],
            'a mark past the end of a short row' => [
                "::: list-table\n- - a\n- - b\n  - ^\n:::\n",
                "| a |\n| b | ^ |\n",
                "|  |  |\n| --- | --- |\n| a |  |\n| b | ^ |\n",
                [],
            ],
        ];
    }

    /**
     * @param string $list
     * @param string|null $native The same table as a native table, where there is one.
     * @param string $output
     * @param array<string> $codes
     */
    #[DataProvider('tables')]
    public function testWritesAMarkThatJoinsNothingAsText(string $list, ?string $native, string $output, array $codes): void
    {
        $trees = [Carve::parse($list), Carve::parse($list, Opts::of(['extensions' => [ListTable::bundle()]]))];
        if ($native !== null) {
            $trees[] = Carve::parse($native);
        }
        foreach ($trees as $tree) {
            $result = (new MarkdownExporter())->export($tree);
            self::assertSame($output, $result->output);
            self::assertSame($codes, $result->codes());
        }
    }

    /**
     * The HTML of the extension reads a count above 10,000 as none, so its rows are data in Markdown too.
     */
    public function testACountAboveTheBoundIsIgnored(): void
    {
        $options = Opts::of(['extensions' => [ListTable::bundle()]]);
        foreach (['10000' => true, '10001' => false, '99999999999999999999' => false] as $count => $heads) {
            foreach (['header-rows', 'Header-Rows', 'header-cols'] as $key) {
                $list = '{' . $key . '=' . $count . "}\n::: list-table\n- - a\n- - b\n:::\n";
                $result = (new MarkdownExporter())->export(Carve::parse($list, $options));

                self::assertSame($heads, str_contains(Carve::render($list, $options), '<th'), $list);
                self::assertSame($heads ? ['table-header-row-demoted'] : [], $result->codes(), $list);
            }
        }
    }

    public function testAHeaderRowInsideTheBodyStartsAGroup(): void
    {
        $list = "::: list-table\n- - a\n  - b\n- -{header-row} c\n  - ^\n- - ^\n  - ^\n:::\n";
        $result = (new MarkdownExporter())->export(Carve::parse($list, Opts::of(['extensions' => [ListTable::bundle()]])));

        self::assertSame("|  |  |\n| --- | --- |\n| a | b |\n| c | ^ |\n|  |  |\n", $result->output);
        self::assertSame(['table-header-row-demoted', 'table-span-flattened', 'table-span-flattened'], $result->codes());
    }
}
