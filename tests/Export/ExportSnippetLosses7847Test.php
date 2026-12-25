<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The exports report a snippet use they write as text with the code, message and place of the HTML render
 * (carve-php#7847, C2-N-093, C2-N-094).
 */
final class ExportSnippetLosses7847Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function refusedUses(): array
    {
        $chain = '';
        for ($i = 0; $i < 40; $i++) {
            $chain .= '{$n' . $i . '}: x {{ $n' . ($i + 1) . " }}\n\n";
        }

        return [
            'unresolved' => ["a {{ \$x }}\n", ['snippet-unresolved']],
            'unresolved block use' => ["{{ \$x }}\n", ['snippet-unresolved']],
            'inside an expanded copy' => ["{\$h}: Z {{ \$q }}\n\n# {{ \$h }}\n", ['snippet-unresolved']],
            'cycle' => ["{\$a}: {{ \$a }}\n\n{{ \$a }}\n", ['snippet-cycle']],
            'depth' => [$chain . "{{ \$n0 }}\n", ['snippet-depth']],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('refusedUses')]
    public function testEveryExportReportsWhatTheRenderReports(string $source, array $codes): void
    {
        $rendered = json_encode(Carve::renderWithDiagnostics($source)->diagnostics, JSON_THROW_ON_ERROR);
        $parsed = Carve::parse($source);
        foreach ([$parsed, Carve::decodeTree(Carve::encodeTree($parsed))] as $tree) {
            foreach ([new MarkdownExporter(), new PlainTextExporter(), new AnsiExporter()] as $exporter) {
                $losses = json_encode($exporter->export($tree)->diagnostics, JSON_THROW_ON_ERROR);
                self::assertSame($rendered, $losses, $exporter::class);
                foreach ($codes as $code) {
                    self::assertStringContainsString('"code":"' . $code . '"', $losses);
                }
            }
        }
    }

    public function testTheTextBudgetIsReportedOnce(): void
    {
        $text = str_repeat('x', 2400);
        $source = '{$v}: ' . $text . "\n\n{#h}\n= " . $text . "\n\n" . str_repeat("{{ \$v }}\n\n", 460) . str_repeat("</#h>\n\n", 460);
        $tree = Carve::parse($source);
        foreach ([new MarkdownExporter(), new PlainTextExporter(), new AnsiExporter()] as $exporter) {
            $losses = json_encode($exporter->export($tree)->diagnostics, JSON_THROW_ON_ERROR);
            self::assertSame(1, substr_count($losses, '"derived-text-budget"'), $exporter::class);
        }
    }

    public function testStrictLossesRefusesAnUnresolvedUse(): void
    {
        $this->expectException(CarveExportError::class);
        (new MarkdownExporter())->export(Carve::parse("a {{ \$x }}\n"), new Options(strictLosses: true));
    }
}
