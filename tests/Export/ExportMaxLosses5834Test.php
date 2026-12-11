<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-js#5834: ports the last case of the 0.1.17 test `test/markdown-image-alt-text.test.ts`, which capped the
 * retained Markdown export losses with `maxRenderLosses`, as carve-js `test/export-max-losses.test.ts` does. 0.2 names
 * the cap `maxLosses` (U-422, C2-H-205).
 */
final class ExportMaxLosses5834Test extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "a ![**alt** _x_](u) `one`{=latex} and `two`{=typst}\n";

    /**
     * @return array<string, array{\MarkupCarve\Carve\Export\MarkdownExporter|\MarkupCarve\Carve\Export\PlainTextExporter|\MarkupCarve\Carve\Export\AnsiExporter}>
     */
    public static function exporters(): array
    {
        return [
            'markdown' => [new MarkdownExporter()],
            'plain' => [new PlainTextExporter()],
            'ansi' => [new AnsiExporter()],
        ];
    }

    #[DataProvider('exporters')]
    public function testKeepsTheFirstMaxLossesLossesAndCountsTheRest(MarkdownExporter|PlainTextExporter|AnsiExporter $exporter): void
    {
        $document = Carve::parse(self::SOURCE);
        $full = $exporter->export($document);
        self::assertSame(['raw-format-dropped', 'raw-format-dropped'], $full->codes());
        self::assertSame(0, $full->suppressedDiagnostics);
        $none = $exporter->export($document, Opts::of(['maxLosses' => 0]));
        self::assertSame($full->output, $none->output);
        self::assertSame([], $none->diagnostics);
        self::assertSame(2, $none->suppressedDiagnostics);
        $one = $exporter->export($document, Opts::of(['maxLosses' => 1]));
        self::assertEquals(array_slice($full->diagnostics, 0, 1), $one->diagnostics);
        self::assertSame(1, $one->suppressedDiagnostics);
    }

    #[DataProvider('exporters')]
    public function testStrictLossesCountsTheSuppressedLossesToo(MarkdownExporter|PlainTextExporter|AnsiExporter $exporter): void
    {
        $document = Carve::parse(self::SOURCE);
        $error = self::thrown(static fn () => $exporter->export($document, Opts::of(['strictLosses' => true, 'maxLosses' => 1])));
        self::assertSame(['raw-format-dropped'], array_map(static fn ($d): string => $d->code->value, $error->diagnostics));
        self::assertSame(1, $error->suppressedDiagnostics);
        self::assertStringContainsString('lost 2 constructs', $error->getMessage());
        $capped = self::thrown(static fn () => $exporter->export($document, Opts::of(['strictLosses' => true, 'maxLosses' => 0])));
        self::assertSame([], $capped->diagnostics);
        self::assertSame(2, $capped->suppressedDiagnostics);
    }

    public function testRefusesAMaxLossesThatIsNotACountAndThe01Name(): void
    {
        $document = Carve::parse(self::SOURCE);
        foreach ([-1, 1.5, '1', null] as $value) {
            try {
                (new MarkdownExporter())->export($document, Opts::of(['maxLosses' => $value]));
                self::fail('maxLosses ' . var_export($value, true) . ' must be refused');
            } catch (CarveOptionError) {
            }
        }
        $this->expectException(CarveOptionError::class);
        (new MarkdownExporter())->export($document, Opts::of(['maxRenderLosses' => 0]));
    }

    private static function thrown(Closure $run): CarveExportError
    {
        try {
            $run();
        } catch (CarveExportError $error) {
            return $error;
        }
        self::fail('no CarveExportError');
    }
}
