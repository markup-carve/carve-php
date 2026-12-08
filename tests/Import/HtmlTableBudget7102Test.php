<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports the node/slot distinction of 0.1.18 HtmlImportSpanBoundTest to C2-M-114.
 */
final class HtmlTableBudget7102Test extends TestCase
{
    public function testDiscardedSvgChargesParsedNodesButNoSlots(): void
    {
        $result = Carve::importDocument('<svg><td colspan="1000">x</td></svg>', ...Opts::import(['from' => 'html', 'maxNodes' => 10]));
        self::assertSame("\n", $result->source);
        self::assertSame([], ImportTree::array($result)['children']);
        self::assertSame(['import-element-dropped'], $result->codes());
    }

    public function testForeignCellInsideRealTableDoesNotChargeSlots(): void
    {
        $html = '<table><tr><td>a<svg><td colspan="1000">x</td></svg></td></tr></table>';
        self::assertSame(Carve::importDocument($html)->source, Carve::importDocument($html, Opts::of(['maxNodes' => 10]))->source);
    }

    public function testMathCellReadAsTextDoesNotChargeSlots(): void
    {
        $html = '<math><mtext><td colspan="1000">x</td></mtext></math>';
        self::assertSame(Carve::importDocument($html)->source, Carve::importDocument($html, Opts::of(['maxNodes' => 10]))->source);
    }

    public function testTemplateContentCountsNodesButNotSlots(): void
    {
        $html = '<template><div><table><tr><td colspan="1000">x</td></tr></table></div></template>';
        self::assertSame([], ImportTree::array(Carve::importDocument($html, Opts::of(['maxNodes' => 7])))['children']);
    }

    public function testOnlyTheFirstTableCaptionIsRead(): void
    {
        $html = '<table><caption>one</caption><caption><table><tr><td colspan="1000">x</td></tr></table></caption>'
            . '<tr><td>y</td></tr></table>';
        self::assertSame(Carve::importDocument($html)->source, Carve::importDocument($html, Opts::of(['maxNodes' => 30]))->source);
    }

    public function testDiscardedListDefinitionAndFootnoteChildrenDoNotChargeSlots(): void
    {
        $inputs = [
            '<ul><div><table><tr><td colspan="1000">x</td></tr></table></div></ul>',
            '<dl><div><table><tr><td colspan="1000">x</td></tr></table></div></dl>',
            '<section role="doc-endnotes"><ol><li><table><tr><td colspan="1000">x</td></tr></table></li></ol></section>',
        ];
        foreach ($inputs as $html) {
            self::assertSame(Carve::importDocument($html)->source, Carve::importDocument($html, Opts::of(['maxNodes' => 10]))->source);
        }
    }

    public function testUnlistedEndnotesSectionTableChargesSlots(): void
    {
        $html = '<section role="doc-endnotes"><table><tr><td colspan="1000">x</td></tr></table></section>';
        self::assertSame('table', ImportTree::array(Carve::importDocument($html))['children'][0]['type']);
        $this->expectException(ImportLimitError::class);

        Carve::importDocument($html, Opts::of(['maxNodes' => 10]));
    }

    public function testRealAndNestedTablesStillChargeSlots(): void
    {
        $inputs = [
            ['<table><tr><td colspan="1000">x</td></tr></table>', 1_004],
            ['<table><tr><td>z<table><tr><td colspan="3">x</td></tr></table></td></tr></table>', 12],
            ['<section role="doc-endnotes"><ol><li id="fn-a"><table><tr><td colspan="1000">x</td></tr></table></li></ol></section>', 1_007],
        ];
        foreach ($inputs as [$html, $boundary]) {
            try {
                Carve::importDocument($html, Opts::of(['maxNodes' => $boundary - 1]));
                self::fail('A live table cell did not charge its covered slots');
            } catch (ImportLimitError) {
            }
            self::assertSame(
                Carve::importDocument($html)->source,
                Carve::importDocument($html, Opts::of(['maxNodes' => $boundary]))->source,
            );
        }
    }

    public function testColumnClampAtOneThousandAndOneThousandOne(): void
    {
        foreach ([1_000, 1_001] as $span) {
            $html = '<table><tr><td colspan="' . $span . '">x</td></tr></table>';
            try {
                Carve::importDocument($html, Opts::of(['maxNodes' => 1_003]));
                self::fail('The 1,000-slot clamp was not charged');
            } catch (ImportLimitError) {
            }
            $imported = Carve::importDocument($html, Opts::of(['maxNodes' => 1_004]));
            self::assertCount(1_000, ImportTree::array($imported)['children'][0]['columns']);
        }
    }

    public function testHeaderRowspanStopsAtTheSplitFromBodyRows(): void
    {
        $html = '<table><tr><th rowspan="2" colspan="3">x</th></tr><tr><td>y</td></tr></table>';
        try {
            Carve::importDocument($html, Opts::of(['maxNodes' => 9]));
            self::fail('The three header columns must be charged');
        } catch (ImportLimitError) {
        }
        $result = Carve::importDocument($html, Opts::of(['maxNodes' => 10]));
        $head = ImportTree::array($result)['children'][0]['children'][0]['children'][0]['children'][0];
        self::assertSame(3, $head['colspan']);
        self::assertArrayNotHasKey('rowspan', $head);
    }

    public function testRowspanZeroChargesTheRemainingRows(): void
    {
        $html = '<table><tr><td rowspan="0">x</td></tr><tr><td>y</td></tr></table>';
        try {
            Carve::importDocument($html, Opts::of(['maxNodes' => 8]));
            self::fail('The covered row slot was not charged');
        } catch (ImportLimitError) {
        }
        $result = Carve::importDocument($html, Opts::of(['maxNodes' => 9]));
        self::assertSame("| x |\n| ^ | y |\n", $result->source);
    }

    public function testInlineOnlyAndFigurePaths(): void
    {
        $ignored = [
            '<details><summary><table><tr><td colspan="1000">x</td></tr></table></summary></details>',
            '<fieldset><legend><table><tr><td colspan="1000">x</td></tr></table></legend></fieldset>',
            '<dl><dt><table><tr><td colspan="1000">x</td></tr></table></dt></dl>',
            '<div role="heading" aria-level="7"><table><tr><td colspan="1000">x</td></tr></table></div>',
        ];
        foreach ($ignored as $html) {
            self::assertSame(Carve::importDocument($html)->source, Carve::importDocument($html, Opts::of(['maxNodes' => 10]))->source);
        }
        $live = [
            '<figure><figcaption><table><tr><td colspan="1000">x</td></tr></table></figcaption></figure>',
            '<summary><table><tr><td colspan="1000">x</td></tr></table></summary>',
            '<figure class="carve-figure-group"><picture><table><tr><td colspan="1000">x</td></tr></table></picture></figure>',
        ];
        foreach ($live as $html) {
            $this->expectLiveTable($html);
        }
    }

    private function expectLiveTable(string $html): void
    {
        try {
            Carve::importDocument($html, Opts::of(['maxNodes' => 20]));
            self::fail('A live table was not charged');
        } catch (ImportLimitError) {
        }
    }
}
