<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Preservation;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Preservation\CarvePreservationError;
use MarkupCarve\Carve\Preservation\TableField;
use MarkupCarve\Carve\Preservation\TableFinding;
use MarkupCarve\Carve\Preservation\TablePreservationOptions;
use MarkupCarve\Carve\Preservation\TableTarget;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-074, C2-T-075: the staged cases CC-3210 to CC-3228 (carve#7668), with the reports of carve-js main.
 */
final class TablePreservationTest extends TestCase
{
    /**
     * @var string
     */
    /**
     * @var string
     */
    private const CAPTIONED = "|= H |\n| x |\n^ Caption\n";

    /**
     * @return array<string, array{string, string, string, array<string, mixed>, int, array<array{string, string, string}>}>
     */
    public static function reports(): array
    {
        $file = dirname(__DIR__) . '/fixtures/table-preservation.json';
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($data['cases'] as $name => $case) {
            $input = isset($case['source']) ? ['source', $case['source']] : ['tree', json_encode($case['tree'], JSON_THROW_ON_ERROR)];
            $out[$name] = [...$input, $case['target'], $case['options'], $case['total'], $case['diagnostics']];
        }

        return $out;
    }

    /**
     * @param string $kind
     * @param string $input
     * @param string $target
     * @param array<string, mixed> $options
     * @param int $total
     * @param array<array{string, string, string}> $expected
     */
    #[DataProvider('reports')]
    public function testReportMatchesCarveJs(string $kind, string $input, string $target, array $options, int $total, array $expected): void
    {
        $tree = $kind === 'source' ? Carve::parse($input) : Carve::decodeTree($input);
        $report = Carve::assessTablePreservation($tree, Opts::tableTarget($target), ...Opts::preservation($options));
        $found = array_map(static fn (TableFinding $f): array => [$f->path, $f->field->value, $f->reason->value], $report->diagnostics);
        $this->assertSame($expected, $found);
        $this->assertSame($total, $report->totalDiagnostics);
        $this->assertSame($total > count($expected), $report->truncated);
        $this->assertFalse($report->complete);
    }

    /**
     * CC-3210: no table gives no finding, and the declared lists do not depend on the target.
     */
    public function testNoTableForEveryTarget(): void
    {
        foreach (TableTarget::cases() as $target) {
            $report = Carve::assessTablePreservation(Carve::parse("a\n"), Opts::tableTarget($target));
            $data = $report->toArray();
            $this->assertSame(0, $report->totalDiagnostics);
            $this->assertFalse($data['complete']);
            $this->assertSame('table-structure-v2', $data['assessment']);
            $this->assertSame($target->value, $data['target']);
            $this->assertSame(array_map(static fn (TableField $f): string => $f->value, TableField::cases()), $data['checked']);
            $this->assertSame(['non-table-semantics', 'assets', 'renderer-extensions', 'host-processing'], $data['unchecked']);
            $this->assertSame(100, $data['maxDiagnostics']);
        }
    }

    /**
     * CC-3225: strict mode with cap 0 throws with the full count, and the combined call gives no output.
     */
    public function testStrictRefusesWithTheReport(): void
    {
        try {
            Carve::renderWithTablePreservation(
                self::CAPTIONED,
                TableTarget::Plain,
                null,
                new TablePreservationOptions(maxDiagnostics: 0, strictPreservation: true),
            );
            $this->fail('no CarvePreservationError');
        } catch (CarvePreservationError $error) {
            $this->assertSame(4, $error->report->totalDiagnostics);
            $this->assertSame([], $error->report->diagnostics);
            $this->assertTrue($error->report->truncated);
            $this->assertSame('table structure loses 4 field(s) in plain', $error->getMessage());
        }
    }

    public function testStrictPassesWithoutFindings(): void
    {
        $report = Carve::assessTablePreservation(
            Carve::parse("|= H |\n| x |\n"),
            TableTarget::Html,
            null,
            new TablePreservationOptions(strictPreservation: true),
        );
        $this->assertSame(0, $report->totalDiagnostics);
    }

    /**
     * @return array<string, array{string|\MarkupCarve\Carve\Preservation\TableTarget, array<string, mixed>}>
     */
    public static function refusedOptions(): array
    {
        return [
            'negative cap' => ['html', ['maxDiagnostics' => -1]],
            'fractional cap' => ['html', ['maxDiagnostics' => 1.5]],
            'string cap' => ['html', ['maxDiagnostics' => '3']],
            'unsupported target' => ['carve', []],
            'strict not a boolean' => ['plain', ['strictPreservation' => 1]],
            'unknown render option' => ['html', ['useColors' => false]],
            'markdown-only option on plain' => ['plain', ['headingShift' => 1]],
            'colors not a boolean' => ['ansi', ['useColors' => 'yes']],
            'bad profile' => [TableTarget::Html, ['profile' => 'tiny']],
        ];
    }

    /**
     * CC-3226: option errors come before the tree is read.
     *
     * @param \MarkupCarve\Carve\Preservation\TableTarget|string $target
     * @param array<string, mixed> $options
     */
    #[DataProvider('refusedOptions')]
    public function testOptionErrorsComeFirst(TableTarget|string $target, array $options): void
    {
        $tree = Carve::parse("| a |\n");
        $this->expectException(CarveOptionError::class);
        Carve::assessTablePreservation($tree, Opts::tableTarget($target), ...Opts::preservation($options));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedTrees(): array
    {
        $cell = '{"type":"table_cell","header":false,"children":[{"type":"cell_paragraph","children":[{"type":"text","value":"a"}]}]%s}';
        $table = '{"type":"document","astVersion":"3.0","children":[{"type":"table","columns":[{"type":"table_column"}],'
            . '"children":[{"type":"table_body","children":[%s]}]}]}';
        $row = static fn (string $extra): string => '{"type":"table_row","children":[' . sprintf($cell, $extra) . ']}';

        return [
            'header id of no cell' => [sprintf($table, $row(',"headerIds":["nope"]')), '/headerIds/0'],
            'header id of a data cell' => [sprintf($table, $row(',"attrs":{"id":"d"}') . ',' . $row(',"headerIds":["d"]')), '/headerIds/0'],
            'row span past the group' => [sprintf($table, $row(',"rowspan":2')), '/children/0'],
        ];
    }

    /**
     * CC-3227: a malformed grid or header id is refused, not assessed (C2-A-092, C2-A-093).
     */
    #[DataProvider('refusedTrees')]
    public function testMalformedTablesAreRefused(string $json, string $pointerEnd): void
    {
        try {
            Carve::decodeTree($json);
            $this->fail('no CarveTreeError');
        } catch (CarveTreeError $error) {
            $this->assertSame($pointerEnd, substr($error->path, -strlen($pointerEnd)));
        }
    }

    public function testCountContradictingItsMarkIsRefused(): void
    {
        $json = json_decode(Carve::encodeTree(Carve::parse("| a | < |\n| b | c |\n")), true, 512, JSON_THROW_ON_ERROR);
        $json['children'][0]['children'][0]['children'][0]['children'][0]['colspan'] = 3;
        $this->expectException(CarveTreeError::class);
        Carve::decodeTree(json_encode($json, JSON_THROW_ON_ERROR));
    }

    /**
     * CC-3228: the HTML output and diagnostics are those of `renderWithDiagnostics()`, beside the report.
     */
    public function testHtmlEnvelopeMatchesRenderWithDiagnostics(): void
    {
        $source = "{.t onclick=x}\n|= H |\n| [x](javascript:y) |\n^ Caption\n";
        foreach ([$source, Carve::parse($source)] as $input) {
            $output = Carve::renderWithTablePreservation(
                $input,
                TableTarget::Html,
                new Options(sourceLines: true),
                new TablePreservationOptions(maxDiagnostics: 5),
            );
            $plain = Carve::renderWithDiagnostics($input, ...Opts::render(['sourceLines' => true]));
            $this->assertSame($plain->html, $output->output);
            $this->assertEquals($plain->diagnostics, $output->diagnostics);
            $this->assertSame(1, $output->preservation->totalDiagnostics);
        }
    }

    public function testExportEnvelopeMatchesTheExport(): void
    {
        $tree = Carve::parse(self::CAPTIONED);
        $output = Carve::renderWithTablePreservation($tree, TableTarget::Markdown);
        $this->assertSame((new MarkdownExporter())->export($tree)->output, $output->output);
        $this->assertSame(3, $output->preservation->totalDiagnostics);
        $ansi = Carve::renderWithTablePreservation(
            self::CAPTIONED,
            TableTarget::Ansi,
            null,
            new TablePreservationOptions(useColors: false),
        );
        $this->assertStringNotContainsString("\e[", $ansi->output);
        $this->assertSame(4, $ansi->preservation->totalDiagnostics);
    }

    /**
     * C2-T-075: an HTML source is parsed once, so the report and the output describe the same include result.
     */
    public function testHtmlSourceIsParsedOnce(): void
    {
        $resolver = new class implements IncludeResolver {
            public int $calls = 0;

            public function resolve(IncludeRequest $request): IncludeResponse
            {
                $this->calls++;

                return new IncludeResponse($this->calls === 1 ? "{onclick=x}\n| a |\n" : "plain\n", 'mem:x');
            }
        };
        $output = Carve::renderWithTablePreservation('{{ x.crv }}', TableTarget::Html, ...Opts::preservation(
            ['includes' => $resolver],
        ));
        $this->assertSame(1, $resolver->calls);
        $this->assertStringContainsString('<table>', $output->output);
        $this->assertSame(1, $output->preservation->totalDiagnostics);
    }

    public function testStrippedAuthoredStyleIsReported(): void
    {
        $tree = Carve::parse("{style=\"color:red\"}\n| a |\n");
        $this->assertSame(0, Carve::assessTablePreservation($tree, TableTarget::Html)->totalDiagnostics);
        $report = Carve::assessTablePreservation(
            $tree,
            TableTarget::Html,
            ...Opts::preservation(['stripAuthoredStyle' => true]),
        );
        $this->assertSame('/children/0/attrs/keyValues/0', $report->diagnostics[0]->path ?? null);
    }

    public function testSuppliedTreeIsUnchanged(): void
    {
        $tree = Carve::parse(self::CAPTIONED);
        $before = Carve::encodeTree($tree);
        Carve::renderWithTablePreservation($tree, TableTarget::Plain);
        $this->assertSame($before, Carve::encodeTree($tree));
    }
}
