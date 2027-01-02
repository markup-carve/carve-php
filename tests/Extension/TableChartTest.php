<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use LogicException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\ChartTable;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\HostServices;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\TableChart;
use MarkupCarve\Carve\Extension\TableDisplay;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-091: the carve-js reference cases (test/table-chart.test.ts), and the cases of the two render paths of this engine.
 */
final class TableChartTest extends TestCase
{
    /**
     * @var string
     */
    private const ISSUE = "{#sales chart=bar}\n|= Quarter |= North |= South |\n| Q1 | 120 | 98 |\n| Q2 | 135 | 104 |\n^ Sales by region\n";

    /**
     * @var list<string>
     */
    private const ROWS = [
        '<thead>', '  <tr><th scope="col">Quarter</th><th scope="col">North</th><th scope="col">South</th></tr>', '</thead>',
        '<tbody>', '  <tr><td>Q1</td><td>120</td><td>98</td></tr>', '  <tr><td>Q2</td><td>135</td><td>104</td></tr>', '</tbody>',
    ];

    /**
     * @var string
     */
    private const JSON = '{"type":"bar","data":{"labels":["Q1","Q2"],"datasets":[{"label":"North","data":[120,135]},'
        . '{"label":"South","data":[98,104]}]}}';

    /**
     * @var string
     */
    private const SCRIPT = '<script type="application/json">' . self::JSON . '</script>';

    /**
     * @var string
     */
    private const NUMBERED = "See </#a> and </#b>.\n\n> {#a .wide chart=bar lang=fr}\n> |= a |= b |\n> | x | 1 |\n"
        . "> ^ Table #: One *b*[^n]\n\n{#b chart=pie}\n|= a |= b |\n| x | 1 |\n^ Table #: Two\n\n"
        . "{#c}\n| x |\n^ Table #: Three\n\n[^n]: note\n";

    /**
     * @param list<string> $lines
     * @param int $by
     */
    private static function indented(array $lines, int $by): string
    {
        return implode("\n", array_map(static fn (string $line): string => str_repeat(' ', $by) . $line, $lines));
    }

    private static function table(string $attribute, string $value = '1'): string
    {
        return "{{$attribute}}\n|= a |= b |\n| x | {$value} |\n";
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\Bundle|null $bundle
     * @param array<string, mixed> $options
     */
    private static function drawn(Document|string $source, ?Bundle $bundle = null, array $options = []): RenderResult
    {
        return Carve::renderWithDiagnostics($source, ...Opts::render(['extensions' => [$bundle ?? TableChart::bundle()]] + $options));
    }

    /**
     * The configurations as a page script reads them: the text up to the first closing tag.
     *
     * @return list<array<mixed>>
     */
    private static function configs(string $html): array
    {
        preg_match_all('/<script type="application\/json">([\s\S]*?)<\/script/i', $html, $found);

        return array_map(static fn (string $json): array => (array)json_decode($json, true, 16, JSON_THROW_ON_ERROR), $found[1]);
    }

    /**
     * @return list<string>
     */
    private static function codes(RenderResult $result): array
    {
        return array_values(array_map(static fn (Diagnostic $d): string => $d->code->value, $result->diagnostics));
    }

    /**
     * @return list<string>
     */
    private static function messages(RenderResult $result): array
    {
        return array_values(array_map(static fn (Diagnostic $d): string => $d->message, $result->diagnostics));
    }

    public function testWritesTheMarkerOfTheChartFenceAboveTheTableInOneFigure(): void
    {
        $result = self::drawn(self::ISSUE);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame(implode("\n", [
            '<figure id="sales" class="chart-figure">',
            '  <figcaption>Sales by region</figcaption>',
            '  <div class="chart" role="img" aria-label="Sales by region">' . self::SCRIPT . '</div>',
            '  <table chart="bar">', self::indented(self::ROWS, 4), '  </table>', '</figure>',
        ]), $result->html);
        $fence = Carve::render(
            "```chart\n" . self::JSON . "\n```\n",
            ...Opts::render(['extensions' => [FencedRender::chart(label: 'Sales by region')]]),
        );
        $this->assertStringContainsString($fence, $result->html);
        $this->assertSame($result->html, Carve::render(self::ISSUE, ...Opts::render(['extensions' => [TableChart::bundle()]])));
    }

    #[DataProvider('types')]
    public function testDrawsEachType(string $type): void
    {
        $result = self::drawn("{chart={$type}}\n|= a |= b |\n| x | 1200 |\n| y | -3 |\n| z | 4.5 |\n");
        $this->assertSame([], $result->diagnostics);
        $this->assertSame(
            [['type' => $type, 'data' => ['labels' => ['x', 'y', 'z'], 'datasets' => [['label' => 'b', 'data' => [1200, -3, 4.5]]]]]],
            self::configs($result->html),
        );
        $this->assertStringContainsString('<div class="chart" role="img" aria-label="chart">', $result->html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function types(): iterable
    {
        yield 'bar' => ['bar'];
        yield 'line' => ['line'];
        yield 'pie' => ['pie'];
    }

    public function testCopiesTheDigitsOfANumberAsWritten(): void
    {
        foreach (['12345678901234567890.10', '-0', '0.50', '4.500'] as $digits) {
            $this->assertStringContainsString('"data":[' . $digits . ']', self::drawn(self::table('chart=bar', $digits))->html);
        }
    }

    public function testLeavesTheRowsOfTheFootOutOfTheData(): void
    {
        $html = self::drawn("{chart=bar footer-rows=1}\n|= a |= b |\n| x | 1 |\n| sum | 1 |\n")->html;
        $this->assertStringContainsString('"labels":["x"]', $html);
        $this->assertStringContainsString('<tfoot>', $html);
    }

    public function testPutsTheTableInACollapsedDetailsElementOnRequestOpenInStaticMode(): void
    {
        $body = ['<table chart="bar">', ...explode("\n", self::indented(self::ROWS, 2)), '</table>'];
        $this->assertStringContainsString(
            "</div>\n  <details>\n    <summary>Data table</summary>\n" . self::indented($body, 4) . "\n  </details>\n</figure>",
            self::drawn(self::ISSUE, TableChart::bundle(table: TableDisplay::Details))->html,
        );
        $bundle = TableChart::bundle(static fn (string $json): string => '<svg></svg>', TableDisplay::Details, 'Zahlen & <b>');
        $this->assertStringContainsString(
            "<details open>\n    <summary>Zahlen &amp; &lt;b&gt;</summary>",
            self::drawn(self::ISSUE, $bundle, ['mode' => 'static'])->html,
        );
    }

    public function testDrawsSeveralChartsInAQuoteAListANoteAndAnotherExtension(): void
    {
        $inner = rtrim(self::table('chart=line', '2'));
        $item = str_replace("\n", "\n  ", $inner);
        $source = self::table('chart=bar') . "\n> " . str_replace("\n", "\n> ", $inner) . "\n\n- x\n\n  {$item}\n\n"
            . "::: details \"D\"\n{$inner}\n:::\n\nA[^n]\n\n[^n]: t\n\n  {$item}\n";
        $result = self::drawn($source, Bundle::merge(Details::bundle(), TableChart::bundle()));
        $this->assertSame([], $result->diagnostics);
        $this->assertSame(['bar', 'line', 'line', 'line', 'line'], array_column(self::configs($result->html), 'type'));
        $this->assertStringContainsString("<blockquote>\n  <figure class=\"chart-figure\">\n    <div class=\"chart\"", $result->html);
    }

    /**
     * @param string $definition
     * @param array<string, mixed> $options
     * @param bool $drawn
     */
    #[DataProvider('snippetValues')]
    public function testReadsTheValueOfASnippetUse(string $definition, array $options, bool $drawn): void
    {
        $result = self::drawn($definition . "\n\n" . self::table('chart=bar', '{{ $n }}'), null, $options);
        $this->assertSame($drawn, str_contains($result->html, '"data":[5]'));
        $this->assertSame($drawn ? [] : ['extension-fallback-rendered'], self::codes($result));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function snippetValues(): iterable
    {
        yield 'text' => ['{$n}: 5', [], true];
        yield 'text under roundtrip' => ['{$n}: 5', ['roundtrip' => true], true];
        yield 'a nested use under roundtrip' => ["{\$m}: 5\n\n{\$n}: {{ \$m }}", ['roundtrip' => true], true];
        yield 'a language' => ['{$n :de}: 5', [], true];
        yield 'a language under roundtrip' => ['{$n :de}: 5', ['roundtrip' => true], true];
        yield 'markup' => ['{$n}: *5*', [], false];
        yield 'markup under roundtrip' => ['{$n}: *5*', ['roundtrip' => true], false];
        yield 'a class' => ['{$n .x}: 5', [], false];
        yield 'a class under roundtrip' => ['{$n .x}: 5', ['roundtrip' => true], false];
    }

    public function testRefusesOptionsItDoesNotKnow(): void
    {
        $this->assertStringContainsString(
            '<details>',
            self::drawn(self::ISSUE, Name::from('table_chart')->create(['table' => 'details']))->html,
        );
        foreach ([['table' => 'hidden'], ['colour' => 'red'], ['build' => 'strrev'], ['summary' => 1]] as $options) {
            try {
                Name::TableChart->create($options);
                $this->fail('accepted ' . key($options));
            } catch (CarveOptionError $error) {
                $this->assertSame('/table_chart/' . key($options), $error->path);
            }
        }
    }

    public function testKeepsTheNumbersTheLinksAndTheNotesWithEachIdOnce(): void
    {
        $result = self::drawn(self::NUMBERED);
        $this->assertSame([], $result->diagnostics);
        $this->assertStringContainsString('See <a href="#a">Table 1</a> and <a href="#b">Table 2</a>.', $result->html);
        $this->assertStringContainsString('<figcaption>Table 1: One <strong>b</strong><a id="fnref1"', $result->html);
        $this->assertStringContainsString('aria-label="Table 1: One b"', $result->html);
        $this->assertStringContainsString('<caption>Table 3: Three</caption>', $result->html);
        preg_match_all('/ id="([^"]*)"/', $result->html, $ids);
        $this->assertSame(['a', 'fnref1', 'b', 'c', 'fn1'], $ids[1]);
    }

    public function testPutsTheLanguageOnTheFigureAndLeavesTheClassesOnTheTable(): void
    {
        $html = self::drawn(self::NUMBERED)->html;
        $this->assertStringContainsString('<figure id="a" class="chart-figure" lang="fr">', $html);
        $this->assertStringContainsString('<table class="wide" chart="bar">', $html);
    }

    public function testMapsTheIdPrefixOntoTheFigureAndItsLinks(): void
    {
        $html = self::drawn(self::NUMBERED, null, ['idPrefix' => 'u-'])->html;
        $this->assertStringContainsString('<figure id="u-a"', $html);
        $this->assertStringContainsString('href="#u-a"', $html);
    }

    public function testKeepsAnIdAndACaptionInsideAnIncludeAndNamesTheFileOfARefusedCell(): void
    {
        $text = self::table('#i chart=bar') . "^ Table #: I\n\n" . self::table('chart=bar', 'bad');
        $resolver = static fn (): array => ['id' => 'x.crv', 'text' => $text];
        $result = self::drawn("See </#i>\n\n{{ x.crv }}\n", null, ['includes' => $resolver]);
        $this->assertStringContainsString('<a href="#i">Table 1</a>', $result->html);
        $this->assertStringContainsString("<figure id=\"i\" class=\"chart-figure\">\n  <figcaption>Table 1: I</figcaption>", $result->html);
        $this->assertCount(1, $result->diagnostics);
        $refused = $result->diagnostics[0];
        $this->assertSame('x.crv', $refused->file);
        $this->assertSame([11, 22], [$refused->includedBy[0]->range?->startOffset, $refused->includedBy[0]->range?->endOffset]);
        $this->assertStringContainsString('bad', self::placed($text, $refused));
    }

    private static function placed(string $source, Diagnostic $diagnostic): string
    {
        $range = $diagnostic->range;

        return $range === null ? '' : substr($source, $range->startOffset, $range->endOffset - $range->startOffset);
    }

    #[DataProvider('refusals')]
    public function testKeepsTheTableAndNamesThePlace(string $source, string $reason, string $place): void
    {
        $result = self::drawn($source);
        $this->assertSame(Carve::render($source), $result->html);
        $this->assertCount(1, $result->diagnostics);
        $diagnostic = $result->diagnostics[0];
        $this->assertSame('extension-fallback-rendered', $diagnostic->code->value);
        $this->assertSame([Severity::Warning, Channel::RenderLoss], [$diagnostic->severity, $diagnostic->channel]);
        $this->assertSame('carve.tableChart kept the table without a chart: ' . $reason, $diagnostic->message);
        $this->assertStringStartsWith($place, self::placed($source, $diagnostic));

        $nested = '> ' . str_replace("\n", "\n> ", rtrim($source)) . "\n";
        $this->assertSame(Carve::render($nested), self::drawn($nested)->html);
        $engine = Engine::renderWithDocumentTransforms($source, [], Opts::of(['extensions' => [TableChart::bundle()]]) ?? []);
        $this->assertEquals($result, $engine);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusals(): iterable
    {
        $two = "|= a |= b |\n";
        $three = "|= a |= b |= c |\n";
        $type = 'the chart type is not one of bar, line, pie';
        $number = 'row 2, column 2 is not a plain number';

        yield 'an unknown type' => ["{chart=radar}\n{$two}| x | 1 |\n", $type, '{chart=radar}'];
        yield 'no type' => ["{chart}\n{$two}| x | 1 |\n", $type, '{chart}'];
        yield 'a non-numeric cell' => ["{chart=bar}\n{$two}| x | many |\n", $number, ' many '];
        yield 'a grouped number' => ["{chart=bar}\n{$two}| x | 1,200 |\n", $number, ' 1,200 '];
        yield 'a percentage' => ["{chart=bar}\n{$two}| x | 12 % |\n", $number, ' 12 % '];
        yield 'a leading zero' => ["{chart=bar}\n{$two}| x | 007 |\n", $number, ' 007 '];
        yield 'an exponent' => ["{chart=bar}\n{$two}| x | 1e3 |\n", $number, ' 1e3 '];
        yield 'an edited number' => ["{chart=bar}\n{$two}| x | {-1-}{+2+} |\n", $number, ' {-1-}{+2+} '];
        yield 'an empty cell' => ["{chart=bar}\n{$three}| x | 1 | 2 |\n| y |  | 3 |\n", 'row 3, column 2 is empty', ' '];
        yield 'a column span' => ["{chart=bar}\n{$three}| x | 7 | < |\n", 'row 2, column 2 is a merged cell', ' 7 '];
        yield 'a row span' => ["{chart=bar}\n{$two}| x | 1 |\n| ^ | 2 |\n", 'row 2, column 1 is a merged cell', ' x '];
        yield 'a label without text' => ["{chart=bar}\n{$two}| :ny: | 1 |\n", 'row 2, column 1 has no text for the chart', ' :ny: '];
        yield 'a series name without text' => ["{chart=bar}\n|= a |=  |\n| x | 1 |\n", 'row 1, column 2 has no text for the chart', '= '];
        yield 'a label of white space' => [
            "{chart=bar}\n{$two}| \u{3000} | 1 |\n", 'row 2, column 1 has no text for the chart', " \u{3000} ",
        ];

        yield 'no header row' => ["{chart=bar}\n| x | 1 |\n", 'the table has no header row', '{chart=bar}'];
        yield 'two header rows' => [
            "{chart=bar}\n{$two}|= c |= d |\n| x | 1 |\n", 'the table has more than one header row', '|= c |= d |',
        ];

        yield 'no data column' => ["{chart=bar}\n|= a |\n| x |\n", 'the table has no data column', '|= a |'];
        yield 'no data row' => ["{chart=bar}\n{$two}", 'the table has no data row', '{chart=bar}'];
        yield 'a short row' => [
            "{chart=bar}\n{$three}| x | 1 |\n", 'row 2 has another number of cells than the header row', '| x | 1 |',
        ];

        // C2-X-091: the first cell or row in document order, whatever condition it breaks.
        yield 'a bad number above a merged cell' => ["{chart=bar}\n{$two}| x | TBD |\n| y | < |\n", $number, ' TBD '];
        yield 'a bad number above a second header row' => ["{chart=bar}\n{$two}| x | TBD |\n|= c |= d |\n", $number, ' TBD '];
        yield 'a merged cell above a short row' => [
            "{chart=bar}\n{$three}| x | 1 | < |\n| y | 1 |\n", 'row 2, column 2 is a merged cell', ' 1 ',
        ];

        yield 'a short row above a bad number' => [
            "{chart=bar}\n{$three}| y | 1 |\n| x | no | 1 |\n", 'row 2 has another number of cells than the header row', '| y | 1 |',
        ];

        yield 'a second pie column' => [
            "{chart=pie}\n{$three}| x | 1 | 2 |\n", 'row 1, column 3 is a second data column of a pie chart', '= c',
        ];

        yield 'a header row in the body' => [
            "{chart=bar body-rows=0 body-header-rows=1}\n{$two}| x | 1 |\n", 'the table has more than one header row', '| x | 1 |',
        ];

        yield 'a second pie column under a later header row' => [
            "{chart=pie header-rows=0 body-rows=\"1,1\" body-header-rows=\"0,1\"}\n| x | 1 | 2 |\n{$three}",
            'row 2, column 3 is a second data column of a pie chart', '= c',
        ];
    }

    public function testKeepsTheCaptionOfAnImageThatStandsInTheCaption(): void
    {
        $tree = (array)json_decode(Carve::encodeTree(Carve::parse(self::ISSUE)), true, flags: JSON_THROW_ON_ERROR);
        $inner = json_decode(Carve::encodeTree(Carve::parse("![alt](a.png)\n^ inner\n")), true, flags: JSON_THROW_ON_ERROR);
        $tree['children'][0]['caption']['children'] = ((array)$inner)['children'];
        $html = self::drawn(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)))->html;
        $this->assertStringContainsString('<figcaption>inner</figcaption>', $html);
    }

    public function testKeepsAChartTableInACellOfAnotherOneAsATable(): void
    {
        $tree = static fn (string $source): array => (array)json_decode(
            Carve::encodeTree(Carve::parse($source)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $inner = $tree("{chart=pie}\n|= a |= b |\n| x | 1 |\n");
        $outer = $tree("{chart=bar}\n|= a |= b |\n| x | 1 |\n");
        $outer['children'][0]['children'][1]['children'][0]['children'][1]['children'] = $inner['children'];
        $document = Carve::decodeTree(json_encode($outer, JSON_THROW_ON_ERROR));

        $result = self::drawn($document);
        $this->assertSame(Carve::render($document), $result->html);
        $this->assertCount(1, $result->diagnostics);
        $this->assertSame('extension-fallback-rendered', $result->diagnostics[0]->code->value);
    }

    public function testReportsTheFirstBadCellOnlyAndDrawsTheOtherTables(): void
    {
        $result = self::drawn("{chart=bar}\n|= a |= b |\n| x | no |\n| y | no |\n\n" . self::table('chart=bar'));
        $this->assertCount(1, $result->diagnostics);
        $this->assertSame('/children/0/slots/table/0/children/1/children/0/children/1', $result->diagnostics[0]->path);
        $this->assertCount(1, self::configs($result->html));
    }

    public function testNamesTheTableThatWasWrittenInsideAnotherExtension(): void
    {
        $result = self::drawn(
            "::: details \"D\"\n" . self::table('chart=bar', 'no') . ":::\n",
            Bundle::merge(Details::bundle(), TableChart::bundle()),
        );
        $this->assertSame(
            '/children/0/slots/body/0/slots/table/0/children/1/children/0/children/1',
            $result->diagnostics[0]->path,
        );
    }

    public function testKeepsAPanelOfAFigureGroupWhoseNumberBelongsToTheTable(): void
    {
        $source = "::: figure\n" . self::table('#p chart=bar') . "^ (a) P\n\n" . self::table('chart=bar') . "^ (b) Q\n:::\n^ Figure #: G\n";
        $result = self::drawn($source);
        $this->assertSame(Carve::render($source), $result->html);
        $this->assertSame([], $result->diagnostics);
    }

    public function testReportsATableWhereItIsWrittenInTheOrderOfTheOtherLosses(): void
    {
        $bad = self::table('chart=bar', 'no');
        $note = "Text\n\n[^n]: Note\n\n  " . str_replace("\n", "\n  ", rtrim($bad)) . "\n";
        $this->assertSame([], self::drawn($note, null, ['strictLosses' => true])->diagnostics);
        $this->assertSame(['destination-denied', 'extension-fallback-rendered'], self::codes(self::drawn("[x](javascript:1)\n\n{$bad}")));
        $this->assertSame(['extension-fallback-rendered', 'destination-denied'], self::codes(self::drawn("{$bad}\n[x](javascript:1)\n")));
        $limited = self::drawn("{$bad}\n{$bad}", null, ['maxLosses' => 1]);
        $this->assertSame([1, 1], [count($limited->diagnostics), $limited->suppressedDiagnostics]);
    }

    public function testChecksTheTableThatALaterTransformLeaves(): void
    {
        $cut = new DocumentTransform('x.cut', static function (Document $view): Document {
            $chart = $view->children[0];
            $table = $chart instanceof BlockExtension ? $chart->slots?->items['table'][0] ?? null : null;
            $body = $table instanceof Table ? $table->children[1] : null;
            $row = $body instanceof TableBody ? $body->children[0] : null;
            if (!$chart instanceof BlockExtension || !$table instanceof Table || !$body instanceof TableBody || !$row instanceof TableRow) {
                throw new LogicException('no chart');
            }
            $rows = [$row->withChildren([$row->children[0]]), ...array_slice($body->children, 1)];
            $table = $table->withChildren([$table->children[0], $body->withChildren($rows)]);

            return $view->withChildren([$chart->withSlots(new NodeSlots(['table' => [$table]]))]);
        });
        $source = "{chart=bar}\n|= a |= b |\n| x | 1 |\n| y | 2 |\n";
        $options = Opts::of(['extensions' => [TableChart::bundle()]]);
        $results = [
            Carve::renderWithDocumentTransforms($source, [$cut], $options),
            Engine::renderWithDocumentTransforms($source, [$cut], $options ?? []),
        ];
        foreach ($results as $result) {
            $this->assertStringNotContainsString('<script', $result->html);
            $this->assertSame(
                ['carve.tableChart kept the table without a chart: row 2 has another number of cells than the header row'],
                self::messages($result),
            );
        }
    }

    public function testCountsAsALossForStrictLossesAllowLossesAndADiff(): void
    {
        $source = self::table('chart=bar', 'no');
        $allowed = ['strictLosses' => true, 'allowLosses' => ['extension-fallback-rendered']];
        $strict = self::drawn($source, null, ['strictLosses' => true]);
        $this->assertSame('', $strict->html);
        $this->assertSame([Severity::Error], array_map(static fn (Diagnostic $d): Severity => $d->severity, $strict->diagnostics));
        $result = self::drawn($source, null, $allowed);
        $this->assertSame([Carve::render($source), []], [$result->html, $result->diagnostics]);
        $tree = Carve::parse($source);
        $options = ['extensions' => [TableChart::bundle()]];
        $this->assertSame(Carve::render($source), Carve::renderDiff($tree, $tree, ...Opts::render($options + $allowed)));
        $this->expectExceptionMessage('strictLosses');
        Carve::renderDiff($tree, $tree, ...Opts::render($options + ['strictLosses' => true]));
    }

    public function testHandsTheConfigurationToTheBuildFunction(): void
    {
        $seen = [];
        $bundle = TableChart::bundle(static function (string $json) use (&$seen): string {
            $seen[] = $json;

            return '<svg></svg>';
        });
        $html = self::drawn(self::ISSUE, $bundle, ['mode' => 'static'])->html;
        $this->assertSame([self::JSON], $seen);
        $this->assertSame(str_replace(self::SCRIPT, '<svg></svg>', self::drawn(self::ISSUE)->html), $html);
        self::drawn("{chart=bar}\n|= a |= `</b>` |\n| `<!--` | 1 |\n", $bundle, ['mode' => 'static']);
        $this->assertSame('{"type":"bar","data":{"labels":["<!--"],"datasets":[{"label":"</b>","data":[1]}]}}', $seen[1]);
    }

    public function testStaticModeWritesTheCoreTableAndReportsTheLossWithoutABuildFunction(): void
    {
        $result = self::drawn(self::ISSUE, null, ['mode' => 'static']);
        $this->assertSame(Carve::render(self::ISSUE), $result->html);
        $this->assertSame(['extension-fallback-rendered'], self::codes($result));
        $this->assertSame('/children/0', $result->diagnostics[0]->path);
    }

    public function testLeavesTheCoreOutputTheFormatTheTreeAndTheExportsAsTheyAre(): void
    {
        $source = self::ISSUE . "\n" . self::table('chart=bar', 'no') . "\nSee </#sales>\n";
        $options = Opts::of(['extensions' => [TableChart::bundle()->withoutRenderers()]]);
        $this->assertSame(
            "<table id=\"sales\" chart=\"bar\">\n  <caption>Sales by region</caption>\n" . self::indented(self::ROWS, 2) . "\n</table>",
            Carve::render(self::ISSUE),
        );
        $this->assertSame(Carve::render("| x | 1 |\n"), self::drawn("| x | 1 |\n")->html);
        $this->assertSame(Carve::format($source), Carve::format($source, $options));
        $tree = Carve::parse($source, $options);
        $this->assertSame(TreeEncoder::canonical(Carve::parse($source)), TreeEncoder::canonical($tree));
        foreach (ExportTarget::cases() as $target) {
            $name = $target->value;
            $this->assertSame(Carve::writeTo($name, $tree), Carve::writeTo($name, $tree, $options), $name);
        }
    }

    public function testDoesNotChangeTheTreeItRenders(): void
    {
        $tree = Carve::parse(self::ISSUE);
        $before = TreeEncoder::canonical($tree);
        Carve::render($tree, ...Opts::render(['extensions' => [TableChart::bundle()]]));
        $this->assertSame($before, TreeEncoder::canonical($tree));
    }

    private static function cells(string $label, string $series): string
    {
        return "{chart=bar}\n|= a |= {$series} |\n| {$label} | 1 |\n";
    }

    #[DataProvider('untrusted')]
    public function testKeepsTheTextOfACellAsData(string $value): void
    {
        $html = self::drawn(self::cells($value, $value), null, ['smartTypography' => false])->html;
        $plain = str_replace('\\\\', '\\', $value);
        $this->assertSame(
            [['type' => 'bar', 'data' => ['labels' => [$plain], 'datasets' => [['label' => $plain, 'data' => [1]]]]]],
            self::configs($html),
        );
        [$before, $rest] = explode('<script type="application/json">', $html, 2);
        $end = (int)strpos($rest, '</script></div>');
        $this->assertDoesNotMatchRegularExpression('/<\/|<!--/', substr($rest, 0, $end));
        $this->assertDoesNotMatchRegularExpression('/<script|<img|<!--/i', $before . substr($rest, $end + 9));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untrusted(): iterable
    {
        yield 'a script end tag' => ['</script><img src=x onerror=alert(1)>'];
        yield 'an upper case end tag' => ['</SCRIPT >'];
        yield 'a comment opener' => ['<!--<script>'];
        yield 'quotes and a backslash' => ['"\'\\\\"'];
        yield 'a prototype key' => ['__proto__'];
        yield 'a constructor key' => ['constructor'];
        yield 'control characters' => ["a\x01\x7f\u{0085}b"];
        yield 'line separators' => ["a\u{2028}\u{2029}b"];
    }

    public function testEscapesOnlyTheCharactersTheClauseNames(): void
    {
        $html = self::drawn(self::cells("a/\x7f\u{2028}é😀\x01\x0b\x0c\x1f", 'b'))->html;
        $this->assertStringContainsString("\"labels\":[\"a/\x7f\u{2028}é😀\\u0001\\u000b\\f\\u001f\"]", $html);
    }

    public function testLeavesOutTheBidirectionalControlsAsTheCellsOfTheTableDo(): void
    {
        $html = self::drawn(self::cells("a\u{202e}b\u{2066}c", "d\u{2069}e"))->html;
        $this->assertDoesNotMatchRegularExpression('/[\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $html);
        $this->assertStringContainsString('{"labels":["abc"],"datasets":[{"label":"de","data":[1]}]}', $html);
    }

    public function testKeepsTheSourceOfSmartPunctuationWhileSmartTypographyIsOff(): void
    {
        $source = self::cells('"q"', 'a -- b') . "^ \"c\"\n";
        $this->assertStringContainsString('"labels":["“q”"],"datasets":[{"label":"a – b"', self::drawn($source)->html);
        $plain = self::drawn($source, null, ['smartTypography' => false])->html;
        $this->assertStringContainsString('"labels":["\\"q\\""],"datasets":[{"label":"a -- b"', $plain);
        $this->assertStringContainsString('aria-label="&quot;c&quot;"', $plain);
    }

    public function testEscapesACaptionInTheAccessibleName(): void
    {
        $source = self::table('chart=bar') . "^ \"><script>alert(1)</script>\n";
        $this->assertStringContainsString(
            'aria-label="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"',
            self::drawn($source, null, ['smartTypography' => false])->html,
        );
    }

    public function testHoldsTheProfilesAndTheUrlPolicy(): void
    {
        $source = self::table('#z chart=bar') . "^ Table #: [C](javascript:alert)\n";
        foreach (['comment', 'minimal'] as $profile) {
            $core = Carve::render($source, ...Opts::render(['profile' => $profile]));
            $this->assertSame($core, self::drawn($source, null, ['profile' => $profile])->html);
        }
        $linked = self::drawn("{chart=bar}\n|= a |= b |\n| [x](javascript:alert) | 1 |\n", null, ['profile' => 'article']);
        $this->assertStringNotContainsString('javascript', $linked->html);
        $this->assertContains('destination-denied', self::codes($linked));
    }

    public function testReadsEachCellAFixedNumberOfTimes(): void
    {
        $small = $this->reads(10, 10);
        $this->assertLessThan($small * 5, $this->reads(40, 10));
        $this->assertLessThan($small * 5, $this->reads(10, 40));
    }

    /**
     * How often the engine is asked about a cell while a table of numbers that snippet uses placed is read.
     */
    private function reads(int $rows, int $columns): int
    {
        $source = "{chart=bar}\n|" . str_repeat('= h |', $columns) . "\n"
            . str_repeat('|' . str_repeat(' [1]{} |', $columns) . "\n", $rows);
        $table = Carve::parse($source)->children[0];
        $this->assertInstanceOf(Table::class, $table);
        $services = new class implements HostServices {
            public int $reads = 0;

            public function plainText(array $nodes): string
            {
                return '';
            }

            public function attributes(Node $node, bool $block, bool $bare, ?string $style): array
            {
                return [];
            }

            public function nextId(string $prefix, ?array $writtenSuffixes): string
            {
                return $prefix;
            }

            public function writtenText(array $nodes): string
            {
                $this->reads++;

                return 'x';
            }

            public function holdsSnippet(Node $node): bool
            {
                $this->reads++;

                return true;
            }

            public function reportCoreOutput(string $name, Node $at, string $message): void
            {
            }
        };
        $chart = new ChartTable($table, $services);
        $this->assertNull($chart->refusal());
        $this->assertCount($columns - 1, ((array)json_decode($chart->json(), true))['data']['datasets'] ?? []);

        return $services->reads;
    }

    public function testRunsBesideAnotherDocumentTransform(): void
    {
        $html = self::drawn("# H\n\n" . self::ISSUE, Bundle::merge(Navigation::headingNumbers(), TableChart::bundle()))->html;
        $this->assertStringContainsString('<figure id="sales" class="chart-figure">', $html);
    }

    /**
     * The fallback copy in static mode keeps the carriers of the snippet uses and the links of an included file.
     *
     * @param string $source
     * @param array<string, mixed> $options
     */
    #[DataProvider('fallbackSources')]
    public function testTheFallbackCopyWritesWhatTheCoreWrites(string $source, array $options): void
    {
        $core = Carve::render($source, ...Opts::render($options));
        $this->assertSame($core, self::drawn($source, null, ['mode' => 'static'] + $options)->html);
        $engine = Opts::of(['extensions' => [TableChart::bundle()], 'mode' => 'static'] + $options);
        $this->assertSame($core, Engine::renderWithDocumentTransforms($source, [], $engine ?? [])->html);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function fallbackSources(): iterable
    {
        $definitions = "{\$n}: 5\n\n{\$b}: *b* [q](u)[^k]\n\n{\$k .x}: {{ \$n }}\n\n[^k]: note\n\n[r]: main.html\n\n";
        $chart = "{#i chart=bar}\n|= a |= {{ \$k }} |\n| {{ \$b }} | {{ \$n }} |\n^ Table #: {{ \$b }}\n";

        yield 'snippet uses' => [$definitions . $chart, []];
        yield 'snippet uses under roundtrip' => [$definitions . $chart, ['roundtrip' => true]];

        $includes = static fn (): array => ['id' => 'x.crv', 'text' => "[r]: inc.html\n\n{\$n}: 8 [r]\n\n" . $chart . "\n[r]\n"];

        yield 'an included file' => [$definitions . "{{ x.crv }}\n\n[r]\n", ['includes' => $includes]];
        yield 'an included file under roundtrip' => [$definitions . "{{ x.crv }}\n", ['includes' => $includes, 'roundtrip' => true]];
    }

    public function testDrawsNoTableOfASnippetDefinition(): void
    {
        $source = "{\$t}: text\n\n{{ \$t }}\n\n" . self::table('CHART=bar');
        $this->assertCount(1, self::configs(self::drawn($source)->html));
    }
}
