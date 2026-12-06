<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Preservation;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Json\TreeError;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Preservation\CarvePreservationError;
use MarkupCarve\Carve\Preservation\TableField;
use MarkupCarve\Carve\Preservation\TableFinding;
use MarkupCarve\Carve\Preservation\TableTarget;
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
        $report = Carve::assessTablePreservation($tree, $target, $options);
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
            $report = Carve::assessTablePreservation(Carve::parse("a\n"), $target);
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
            Carve::renderWithTablePreservation(self::CAPTIONED, 'plain', ['strictPreservation' => true, 'maxDiagnostics' => 0]);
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
        $report = Carve::assessTablePreservation(Carve::parse("|= H |\n| x |\n"), 'html', ['strictPreservation' => true]);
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
        $broken = new Node('document', [new Node('table')]);
        $this->expectException(OptionError::class);
        Carve::assessTablePreservation($broken, $target, $options);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedTrees(): array
    {
        $cell = '{"type":"table_cell","header":false,"children":[{"type":"cell_paragraph","children":[{"type":"text","value":"a"}]}]%s}';
        $table = '{"type":"document","astVersion":"2.0","children":[{"type":"table","columns":[{"type":"table_column"}],'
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
            $this->fail('no TreeError');
        } catch (TreeError $error) {
            $this->assertSame($pointerEnd, substr($error->pointer, -strlen($pointerEnd)));
        }
    }

    public function testCountContradictingItsMarkIsRefused(): void
    {
        $tree = Carve::parse("| a | < |\n| b | c |\n");
        $cell = self::first(self::first(self::first(self::first($tree))));
        $cell->f['colspan'] = 3;
        $this->expectException(TreeError::class);
        Carve::assessTablePreservation($tree, 'html');
    }

    /**
     * CC-3228: the HTML output and diagnostics are those of `renderWithDiagnostics()`, beside the report.
     */
    public function testHtmlEnvelopeMatchesRenderWithDiagnostics(): void
    {
        $source = "{.t onclick=x}\n|= H |\n| [x](javascript:y) |\n^ Caption\n";
        foreach ([$source, Carve::parse($source)] as $input) {
            $output = Carve::renderWithTablePreservation($input, 'html', ['sourceLines' => true, 'maxDiagnostics' => 5]);
            $plain = Carve::renderWithDiagnostics($input, ['sourceLines' => true]);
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
        $ansi = Carve::renderWithTablePreservation(self::CAPTIONED, 'ansi', ['useColors' => false]);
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

            public function resolve(array $request): array
            {
                $this->calls++;

                return ['text' => $this->calls === 1 ? "{onclick=x}\n| a |\n" : "plain\n", 'id' => 'mem:x'];
            }
        };
        $output = Carve::renderWithTablePreservation('{{ x.crv }}', 'html', ['includes' => $resolver]);
        $this->assertSame(1, $resolver->calls);
        $this->assertStringContainsString('<table>', $output->output);
        $this->assertSame(1, $output->preservation->totalDiagnostics);
    }

    public function testStrippedAuthoredStyleIsReported(): void
    {
        $tree = Carve::parse("{style=\"color:red\"}\n| a |\n");
        $this->assertSame(0, Carve::assessTablePreservation($tree, 'html')->totalDiagnostics);
        $report = Carve::assessTablePreservation($tree, 'html', ['stripAuthoredStyle' => true]);
        $this->assertSame('/children/0/attrs/keyValues/0', $report->diagnostics[0]->path ?? null);
    }

    public function testSuppliedTreeIsUnchanged(): void
    {
        $tree = Carve::parse(self::CAPTIONED);
        $before = Carve::encodeTree($tree);
        Carve::renderWithTablePreservation($tree, 'plain');
        $this->assertSame($before, Carve::encodeTree($tree));
    }

    private static function first(Node $node): Node
    {
        $child = $node->children[0] ?? null;
        self::assertInstanceOf(Node::class, $child);

        return $child;
    }
}
