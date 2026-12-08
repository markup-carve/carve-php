<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportLimitOption;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports the 0.1.18 HtmlImportSpanBoundTest and its caller budget to the 0.2 import entries.
 */
final class HtmlImportNodeBudgetTest extends TestCase
{
    public function testBudgetCountsParsedNodesAtItsBoundary(): void
    {
        try {
            Carve::importDocument('<p>x</p>', ...Opts::import(['from' => 'html', 'maxNodes' => 1]));
            self::fail('A budget below the parsed node count must refuse the import');
        } catch (ImportLimitError $error) {
            self::assertSame([ImportFormat::Html, ImportLimitOption::MaxNodes, 1], [$error->from, $error->option, $error->limit]);
        }
        self::assertSame("x\n", HtmlImporter::import('<p>x</p>', ['maxNodes' => 2])->source);
        self::assertSame("x\n", Carve::importDocument('<p>x</p>', ...Opts::import(['from' => 'html', 'maxNodes' => 3]))->source);
    }

    public function testColumnSpanClampsBeforeBudgetOrAllocation(): void
    {
        foreach ([1_000, 1_001, 1_000_000_000] as $span) {
            $html = '<table><tr><td colspan="' . $span . '">x</td></tr></table>';
            try {
                Carve::importDocument($html, Opts::of(['maxNodes' => 1_003]));
                self::fail('The generated cells must count against maxNodes');
            } catch (ImportLimitError) {
            }
            $result = Carve::importDocument($html, Opts::of(['maxNodes' => 1_004]));
            self::assertCount(1_000, ImportTree::array($result)['children'][0]['columns']);
            self::assertSame(4_002, strlen($result->source));
            self::assertSame([], $result->codes());
        }
    }

    public function testRowSpanChargesGeneratedCellsWithoutUnboundedAllocation(): void
    {
        $html = '<table><tr><td rowspan="1000000000">x</td><td>a</td></tr>'
            . str_repeat('<tr><td>b</td></tr>', 19) . '</table>';
        $result = Carve::importDocument($html);
        self::assertSame(20, ImportTree::array($result)['children'][0]['children'][0]['children'][0]['children'][0]['rowspan']);
        $this->expectException(ImportLimitError::class);
        Carve::importDocument($html, Opts::of(['maxNodes' => 82]));
    }

    public function testMixedSpanChargesEveryCoveredSlotInListTable(): void
    {
        // CC-2601, C2-M-114: the 0.1 span bound applies to list tables too.
        $html = '<table><tr><td rowspan="3" colspan="3"><p>x</p><p>y</p></td></tr><tr></tr><tr></tr></table>';
        try {
            Carve::importDocument($html, Opts::of(['listTable' => true, 'maxNodes' => 17]));
            self::fail('A mixed span must charge all covered slots');
        } catch (ImportLimitError) {
        }
        self::assertStringContainsString('::: list-table', Carve::importDocument(
            $html,
            Opts::of(['listTable' => true, 'maxNodes' => 18]),
        )->source);
    }

    public function testInvalidAndNonHtmlBudgetOptionsAreRejected(): void
    {
        foreach ([-1, 1.5, '2', null] as $value) {
            try {
                Carve::importDocument('<p>x</p>', Opts::of(['maxNodes' => $value]));
                self::fail('Invalid maxNodes option accepted');
            } catch (CarveOptionError) {
            }
        }
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('x', ...Opts::import(['from' => 'gfm', 'maxNodes' => 1]));
    }
}
