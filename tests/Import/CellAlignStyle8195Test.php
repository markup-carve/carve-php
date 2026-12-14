<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-040 (carve#8195): a cell `style` is read as declarations, so other renderers' alignment spellings give the
 * alignment and the other declarations stay the `style` key.
 */
final class CellAlignStyle8195Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function styles(): array
    {
        return [
            'markdown-it' => ['text-align:right', "{aligns=right}\n| a |\n"],
            'older cmark-gfm' => ['text-align: right', "{aligns=right}\n| a |\n"],
            'case and spacing' => ['TEXT-ALIGN : Right ;', "{aligns=right}\n| a |\n"],
            'mixed style' => ['text-align:right; color:red', "{aligns=right}\n|{style=color:red} a |\n"],
            'mixed style, alignment last' => [' color:red ;text-align:center', "{aligns=center}\n|{style=color:red} a |\n"],
            'important' => ['text-align: right !important', "{aligns=right}\n| a |\n"],
            'important before a later plain one' => ['text-align:left!important;text-align:right', "{aligns=left}\n| a |\n"],
            'value outside the set' => ['text-align: justify', "|{style=\"text-align: justify\"} a |\n"],
            'last one outside the set' => ['text-align:right;text-align:justify', "|{style=text-align:right;text-align:justify} a |\n"],
            'vertical after another declaration' => ['color:red;vertical-align:Top', "{valigns=top}\n|{style=color:red} a |\n"],
            'invalid vertical beside a valid text-align' => [
                'vertical-align: sub; text-align: right',
                "{aligns=right}\n|{style=\"vertical-align: sub\"} a |\n",
            ],
            'piece without colon' => ['junk; text-align: right', "{aligns=right}\n|{style=junk} a |\n"],
        ];
    }

    #[DataProvider('styles')]
    public function testCellStyle(string $style, string $expected): void
    {
        $html = '<table><tr><td style="' . $style . '">a</td></tr></table>';

        $this->assertSame($expected, Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }

    public function testRemainingStyleKeepsItsPlaceAndTheAlignAttributeIsDropped(): void
    {
        $html = '<table><tr><td data-a="1" style="text-align:right; color:red" align="center" data-b="2">a</td></tr></table>';
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $this->assertSame("{aligns=right}\n|{data-a=1 style=color:red data-b=2} a |\n", $result->source);
        $this->assertSame(['import-attribute-dropped'], $result->codes());
    }

    public function testMarkdownExportKeepsTheAlignment(): void
    {
        $html = '<table><thead><tr><th style="text-align:right">b</th></tr></thead>'
            . '<tbody><tr><td style="text-align:right">1</td></tr></tbody></table>';
        $imported = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $this->assertSame("|={>} b |\n| 1 |\n", $imported->source);
        $this->assertStringContainsString('| ---: |', Carve::writeTo('markdown', Carve::parse($imported->source)));
    }
}
