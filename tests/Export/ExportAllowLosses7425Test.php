<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Preservation\TableTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7425: the Markdown, plain-text and ANSI exports take their own loss codes in `allowLosses` beside the
 * render-loss codes; the HTML render and the imports keep refusing them (C2-T-027), and an unknown code is refused
 * everywhere.
 */
final class ExportAllowLosses7425Test extends TestCase
{
    /**
     * @var string
     */
    private const LIST = "a. Starter\nb. Team\n";

    /**
     * @var string
     */
    private const RAW = "a `one`{=latex} and `two`{=typst}\n";

    /**
     * @return array<string, array{0: string}>
     */
    public static function exportTargets(): array
    {
        return ['markdown' => ['markdown'], 'plain' => ['plain'], 'ansi' => ['ansi']];
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Export\MarkdownExporter|\MarkupCarve\Carve\Export\PlainTextExporter|\MarkupCarve\Carve\Export\AnsiExporter}>
     */
    public static function exporters(): array
    {
        return [
            'markdown' => [new MarkdownExporter()],
            'plain' => [new PlainTextExporter()],
            'ansi' => [new AnsiExporter(false)],
        ];
    }

    public function testTheCommandAcceptsAnExportCodeForMarkdown(): void
    {
        $args = ['render', '--to', 'markdown', '--strict-losses', '--allow-loss', 'list-style-dropped', '-'];

        self::assertSame([0, "1. Starter\n2. Team\n", ''], self::command($args, self::LIST));
    }

    #[DataProvider('exportTargets')]
    public function testTheCommandAcceptsEveryExportCodeOnEveryExport(string $target): void
    {
        foreach (ExportLossCode::cases() as $code) {
            $args = ['render', '--to', $target, '--allow-loss', $code->value, '-'];
            [$status, $out] = self::command($args, self::LIST);
            self::assertSame(0, $status, $target . ' ' . $code->value);
            self::assertStringContainsString('Starter', $out);
        }
    }

    #[DataProvider('exportTargets')]
    public function testAnAllowedCodeCountsForNeitherStrictLossesNorTheCap(string $target): void
    {
        $args = [
            'render', '--to', $target, '--strict-losses', '--max-render-losses', '0', '--allow-loss',
            'raw-format-dropped', '--allow-loss', 'list-style-dropped', '-',
        ];
        [$status, , $err] = self::command($args, self::RAW);

        self::assertSame(0, $status);
        self::assertSame('', $err);
    }

    #[DataProvider('exportTargets')]
    public function testTheCommandRefusesAnUnknownCodeOnAnExport(string $target): void
    {
        [$status, $out, $err] = self::command(['render', '--to', $target, '--allow-loss', 'nope', '-'], self::LIST);

        self::assertSame(2, $status);
        self::assertSame('', $out);
        self::assertStringStartsWith('carve[usage]:', $err);
    }

    public function testTheHtmlRenderStillRefusesAnExportCode(): void
    {
        foreach (['list-style-dropped', 'table-span-flattened', 'nope'] as $code) {
            [$status, $out, $err] = self::command(['render', '--to', 'html', '--allow-loss', $code, '-'], self::LIST);
            self::assertSame(2, $status, $code);
            self::assertSame('', $out);
            self::assertStringStartsWith('carve[usage]:', $err);
        }
    }

    public function testTheImportStillRefusesAnExportCode(): void
    {
        $args = ['import', '--from', 'html', '--allow-loss', 'list-style-dropped', '-'];

        self::assertSame(2, self::command($args, '<p>a</p>')[0]);
    }

    #[DataProvider('exporters')]
    public function testTheLibraryExportsTakeTheTypedCodes(MarkdownExporter|PlainTextExporter|AnsiExporter $exporter): void
    {
        $document = Carve::parse(self::LIST . "\n" . self::RAW);
        $full = $exporter->export($document);
        self::assertContains('raw-format-dropped', $full->codes());
        $options = new Options(
            allowLosses: [ExportLossCode::ListStyleDropped, DiagnosticCode::RawFormatDropped],
            strictLosses: true,
            maxLosses: 0,
        );
        $allowed = $exporter->export($document, $options);

        self::assertSame($full->output, $allowed->output);
        self::assertSame([], $allowed->diagnostics);
        self::assertSame(0, $allowed->suppressedDiagnostics);
    }

    public function testTheMarkdownExportKeepsTheLossesItWasNotAllowed(): void
    {
        $document = Carve::parse(self::LIST . "\n" . self::RAW);
        $result = (new MarkdownExporter())->export($document, new Options(allowLosses: [ExportLossCode::ListStyleDropped]));

        self::assertSame(['raw-format-dropped', 'raw-format-dropped'], $result->codes());
    }

    public function testTheHtmlRenderRefusesATypedExportCode(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::render(self::LIST, new Options(allowLosses: [ExportLossCode::ListStyleDropped]));
    }

    public function testTheImportRefusesATypedExportCode(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('<p>a</p>', new Options(allowLosses: [ExportLossCode::TableSpanFlattened]));
    }

    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Preservation\TableTarget}>
     */
    public static function tableExportTargets(): array
    {
        return ['markdown' => [TableTarget::Markdown], 'plain' => [TableTarget::Plain], 'ansi' => [TableTarget::Ansi]];
    }

    #[DataProvider('tableExportTargets')]
    public function testTablePreservationExportsTakeTheTypedCodes(TableTarget $target): void
    {
        $options = new Options(allowLosses: [ExportLossCode::ListStyleDropped, DiagnosticCode::RawFormatDropped]);
        $document = Carve::parse(self::LIST . "\n" . self::RAW);

        self::assertSame(0, Carve::assessTablePreservation($document, $target, $options)->totalDiagnostics);
        self::assertSame([], Carve::renderWithTablePreservation($document, $target, $options)->diagnostics);
    }

    public function testTablePreservationHtmlRefusesATypedExportCode(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::assessTablePreservation(
            Carve::parse(self::LIST),
            TableTarget::Html,
            new Options(allowLosses: [ExportLossCode::ListStyleDropped]),
        );
    }

    public function testTypedOptionsRefuseACodeOfAnotherChannel(): void
    {
        $this->expectException(CarveOptionError::class);
        new Options(allowLosses: [DiagnosticCode::BareHtmlTag]);
    }

    /**
     * @param array<string> $args
     * @param string $stdin
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function command(array $args, string $stdin): array
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
