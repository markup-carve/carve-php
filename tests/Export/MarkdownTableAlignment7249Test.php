<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7249: the header mark wins over `aligns` in the GFM separator row (C2-B-213).
 */
final class MarkdownTableAlignment7249Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'right over left' => ["{aligns=left}\n|={>} A |\n| a |\n", "| A |\n| ---: |\n| a |\n"],
            'left over right' => ["{aligns=right}\n|={<} A |\n| a |\n", "| A |\n| :--- |\n| a |\n"],
            'center over right' => ["{aligns=right}\n|={~} A |\n| a |\n", "| A |\n| :---: |\n| a |\n"],
            'second column' => ["{aligns=left,left}\n|= B |={>} A |\n| b | a |\n", "| B | A |\n| :--- | ---: |\n| b | a |\n"],
            'matching control' => ["{aligns=right}\n|={>} A |\n| a |\n", "| A |\n| ---: |\n| a |\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testResolvedColumnAlignment(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testImportedSpansKeepEachCellInItsColumn(): void
    {
        $tree = Carve::importDocument(
            '<table><tr><th>Plan</th><th>Cost</th><th>Tax</th></tr><tr><td rowspan="2">A</td><td>20</td><td>2</td></tr>'
            . '<tr><td>30</td><td>3</td></tr><tr><td colspan="2">Total tax</td><td>5</td></tr></table>',
        )->tree;
        $marked = Carve::parse("|= Plan |= Cost |= Tax |\n| A | 20 | 2 |\n| ^ | 30 | 3 |\n| Total tax | < | 5 |\n");
        $markdown = "| Plan | Cost | Tax |\n| --- | --- | --- |\n| A | 20 | 2 |\n|  | 30 | 3 |\n| Total tax |  | 5 |\n";

        self::assertSame($markdown, Carve::writeTo('markdown', $tree));
        self::assertSame($markdown, Carve::writeTo('markdown', $marked));
        $ansi = (new AnsiExporter(useColors: false))->export($tree)->output;
        self::assertStringContainsString("│           │ 30   │ 3   │\n│ Total tax │      │ 5   │", $ansi);
        self::assertSame((new AnsiExporter(useColors: false))->export($marked)->output, $ansi);
        self::assertSame("Plan | Cost | Tax\nA | 20 | 2\n30 | 3\nTotal tax | 5\n", Carve::writeTo('plain', $tree));
    }

    public function testAColumnTakesTheAlignmentOfTheCellsThatStandInIt(): void
    {
        $tree = Carve::importDocument('<table><tr><td rowspan="2">a</td><td>b</td></tr><tr><td align="right">c</td></tr></table>')->tree;

        self::assertSame("|  |  |\n| --- | ---: |\n| a | b |\n|  | c |\n", Carve::writeTo('markdown', $tree));
    }

    public function testACountPastTheLastColumnWritesNoSlots(): void
    {
        $json = Carve::encodeTree(Carve::parse("| a | b |\n| c | d |\n", positions: false));
        $wide = preg_replace('/"type":"table_cell"/', '"colspan":1000000,"type":"table_cell"', $json, 1);

        self::assertSame(
            "|  |  |  |\n| --- | --- | --- |\n| a |  | b |\n| c | d |  |\n",
            Carve::writeTo('markdown', Carve::decodeTree((string)$wide)),
        );
    }

    public function testRowHeaderColumnsAreReportedAsDemoted(): void
    {
        $tree = Carve::parse("{body-rows=1 body-header-cols=1}\n|= City |= Revenue |\n| Paris | 12 |\n");
        $result = (new MarkdownExporter())->export($tree);

        self::assertSame("| City | Revenue |\n| --- | --- |\n| Paris | 12 |\n", $result->output);
        self::assertSame(['table-header-cell-demoted'], $result->codes());
    }

    public function testADataCellInTheHeadGivesItsColumnNoAlignment(): void
    {
        $tree = Carve::parse("{header-rows=2}\n|={>v} Price |\n|{<^} USD |\n| 42 |\n");

        self::assertSame("| Price |\n| ---: |\n| USD |\n| 42 |\n", Carve::writeTo('markdown', $tree));
    }
}
